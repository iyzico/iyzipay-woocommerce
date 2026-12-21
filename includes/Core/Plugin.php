<?php

namespace Iyzico\IyzipayWoocommerce\Core;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Admin\OnboardingScreen;
use Iyzico\IyzipayWoocommerce\Checkout\CheckoutForm;
use Iyzico\IyzipayWoocommerce\Common\Helpers\BlocksSupport;
use Iyzico\IyzipayWoocommerce\Common\Helpers\GoogleProductsXml;
use Iyzico\IyzipayWoocommerce\Common\Helpers\IyzicoHttpClient;
use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;
use Iyzico\IyzipayWoocommerce\Common\Helpers\WebhookHelper;
use Iyzico\IyzipayWoocommerce\Common\Hooks\AdminHooks;
use Iyzico\IyzipayWoocommerce\Common\Hooks\PublicHooks;
use Iyzico\IyzipayWoocommerce\Common\Traits\PluginLoader;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use Iyzico\IyzipayWoocommerce\Pwi\Pwi;

class Plugin
{

    use PluginLoader;

    private const DB_UPDATE_EVENT = 'iyzico_db_update';
    private const LEGACY_LOGS_OPTION = 'iyzico_legacy_logs_deleted';
    private const DB_UPDATE_LOCK = 'iyzico_db_update_lock';
    private const DB_UPDATE_LOCK_TTL = 600; // seconds before a crashed migration's lock may be taken over
    private const PWI_DEFAULT_FLAG = 'iyzico_pwi_default_migrated';

    public static function activate()
    {
        WebhookHelper::getKey();

        // Open the setup screen once after activation (skipped when API keys already exist).
        set_transient('iyzico_onboarding_redirect', 1, 30);

        // Ürün feed'i yalnızca mağaza sahibi ayarlardan açıkça izin verdiyse planlanır
        // (başarılı migration bunu zaten yapar).
        if (!self::runDatabaseUpdate()) {
            GoogleProductsXml::syncSchedule();
        }
    }

    /**
     * Deactivation is non-destructive: payment records and settings are kept.
     * Destructive cleanup lives in uninstall.php.
     */
    public static function deactivate()
    {
        wp_clear_scheduled_hook('iyzico_generate_google_products_xml');
        wp_clear_scheduled_hook('iyzico_generate_google_products_xml_activation');
        wp_clear_scheduled_hook(self::DB_UPDATE_EVENT);

        flush_rewrite_rules();
    }

    public function run()
    {
        add_action('init', [$this, 'loadTextDomain']);

        add_action('iyzico_generate_google_products_xml', [GoogleProductsXml::class, 'runScheduled']);
        add_action('iyzico_generate_google_products_xml_activation', [GoogleProductsXml::class, 'runScheduled']);

        // Multisite: deleting a site drops its iyzico tables together with its core tables.
        add_filter('wpmu_drop_tables', [self::class, 'addSiteTablesToDrop'], 10, 2);

        // Then load dependencies and register hooks
        $this->loadDependencies();
        // Before any hook can reach the SDK: every iyzico API call gets connect/total timeouts.
        IyzicoHttpClient::register();
        $this->defineAdminHooks();
        $this->definePublicHooks();
        $this->initPaymentGateway();
        WebhookHelper::getKey();

        // Schema updates never run inline on a storefront request: admin page loads run them,
        // other requests only queue a cron event (covers auto-updates with no admin visit).
        add_action(is_admin() ? 'admin_init' : 'init', [$this, 'checkDatabaseUpdate']);
        add_action(self::DB_UPDATE_EVENT, [self::class, 'runScheduledDatabaseUpdate']);

        // Logs now go to WooCommerce's logger; remove the folders older versions wrote to.
        add_action(is_admin() ? 'admin_init' : 'init', [self::class, 'maybeDeleteLegacyLogs']);

        BlocksSupport::init();
        HighPerformanceOrderStorageSupport::init();
    }

    /**
     * wpmu_drop_tables filter (wp_uninitialize_site()): adds the deleted site's payment table and the
     * legacy saved-card table to the tables WordPress drops. Each name is dropped with
     * DROP TABLE IF EXISTS, so a card table that was never created is harmless.
     *
     * @param string[] $tables
     * @param int      $siteId
     *
     * @return string[]
     */
    public static function addSiteTablesToDrop($tables, $siteId)
    {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix((int) $siteId);
        $tables = (array) $tables;
        $tables[] = $prefix.'iyzico_order';
        $tables[] = $prefix.'iyzico_card';

        return $tables;
    }

    public function loadTextDomain(): void
    {
        // The plugin ships its own catalogs in i18n/languages; WordPress only looks in wp-content/languages by itself.
        load_plugin_textdomain('iyzico-woocommerce', false, IYZICO_PLUGIN_LANG_PATH); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
    }

    private function loadDependencies(): void
    {
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/BlocksSupport.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/HighPerformanceOrderStorageSupport.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/GoogleProductsXml.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/PluginUpdateHandler.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/IyzicoHttpClient.php';

        require_once IYZICO_PLUGIN_PATH.'/includes/Admin/SettingsPage.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Admin/OnboardingScreen.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Hooks/AdminHooks.php';

        require_once IYZICO_PLUGIN_PATH.'/includes/Checkout/CheckoutSettings.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Helpers/WebhookHelper.php';

        require_once IYZICO_PLUGIN_PATH.'/includes/Common/Hooks/PublicHooks.php';

        require_once IYZICO_PLUGIN_PATH.'/includes/Checkout/CheckoutForm.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Checkout/BlocksCheckoutMethod.php';

        require_once IYZICO_PLUGIN_PATH.'/includes/Pwi/Pwi.php';
        require_once IYZICO_PLUGIN_PATH.'/includes/Pwi/BlocksPwiMethod.php';
    }

    private function defineAdminHooks()
    {
        if (is_admin()) {
            add_filter(
                'plugin_action_links_'.plugin_basename(IYZICO_PLUGIN_BASEFILE),
                [$this, 'actionLinks']
            );

            $adminHooks = new AdminHooks();
            $adminHooks->register();

            (new OnboardingScreen())->register();
        }
    }

    private function definePublicHooks()
    {
        $publicHooks = new PublicHooks();
        $publicHooks->register();
    }

    private function initPaymentGateway()
    {
        add_filter('woocommerce_payment_gateways', [$this, 'addGateways']);
    }

    /**
     * Once per site: deletes log_files/ (plugin folder) and uploads/iyzico-logs-<hash>/ left by
     * earlier versions. If a folder cannot be removed it is retried at most once a day.
     */
    public static function maybeDeleteLegacyLogs(): void
    {
        if (get_option(self::LEGACY_LOGS_OPTION) === '1' || get_transient(self::LEGACY_LOGS_OPTION) !== false) {
            return;
        }

        try {
            Logger::deleteLegacyLogFiles();
        } catch (\Throwable $e) {
            (new Logger())->error('iyzico: old log folders could not be removed: '.$e->getMessage());
        }

        $uploadDir = wp_upload_dir(null, false);
        $remaining = is_dir(IYZICO_PLUGIN_PATH.'/log_files')
            || !empty(glob(trailingslashit($uploadDir['basedir']).'iyzico-logs-*', GLOB_ONLYDIR));

        if ($remaining) {
            set_transient(self::LEGACY_LOGS_OPTION, time(), DAY_IN_SECONDS);

            return;
        }

        update_option(self::LEGACY_LOGS_OPTION, '1', true);
    }

    public function checkDatabaseUpdate()
    {
        if (!self::isDatabaseOutdated()) {
            return;
        }

        if (is_admin() && !wp_doing_ajax()) {
            self::runDatabaseUpdate();

            return;
        }

        if (!wp_next_scheduled(self::DB_UPDATE_EVENT)) {
            wp_schedule_single_event(time(), self::DB_UPDATE_EVENT);
        }
    }

    public static function runScheduledDatabaseUpdate(): void
    {
        if (!self::isDatabaseOutdated()) {
            return;
        }

        // Back off after a failed run instead of re-queuing on the next storefront request.
        if (!self::runDatabaseUpdate() && !wp_next_scheduled(self::DB_UPDATE_EVENT)) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::DB_UPDATE_EVENT);
        }
    }

    private static function isDatabaseOutdated(): bool
    {
        return version_compare((string) get_option('iyzico_db_version', '0'), IYZICO_DB_VERSION, '<');
    }

    /**
     * Runs the schema update under an options-row lock and records the schema version only after
     * the order table is verified, so a failed or concurrent run is retried instead of being skipped.
     */
    private static function runDatabaseUpdate(): bool
    {
        $lockOwner = self::acquireDatabaseUpdateLock();
        if ($lockOwner === null) {
            return false;
        }

        try {
            $created = DatabaseManager::createTables();
            $updated = DatabaseManager::updateTables();

            if (!$created || !$updated || !self::isOrderTableReady()) {
                (new Logger())->error('iyzico database update could not be verified, it will be retried.');

                return false;
            }

            update_option('iyzico_db_version', IYZICO_DB_VERSION, true);

            // Older versions stored the webhook key with autoload off although it is read on every request.
            if (function_exists('wp_set_option_autoload')) {
                wp_set_option_autoload(WebhookHelper::KEY_OPTION, true);
            }
        } catch (\Throwable $e) {
            (new Logger())->error('iyzico database update failed: '.$e->getMessage());

            return false;
        } finally {
            self::releaseDatabaseUpdateLock($lockOwner);
        }

        // Housekeeping, not schema: a failure here must not undo the version recorded above.
        try {
            GoogleProductsXml::syncSchedule();
            self::preservePwiDefault();
        } catch (\Throwable $e) {
            (new Logger())->error('iyzico post-update housekeeping failed: '.$e->getMessage());
        }

        return true;
    }

    /**
     * Pay with iyzico used to be enabled by default while its settings were never saved. A store
     * already set up with iyzico keeps it enabled; new installs start with it off. Runs once.
     */
    private static function preservePwiDefault(): void
    {
        if (get_option(self::PWI_DEFAULT_FLAG) !== false) {
            return;
        }

        $checkoutSettings = get_option('woocommerce_iyzico_settings');

        if (get_option('woocommerce_pwi_settings') === false
            && is_array($checkoutSettings)
            && !empty($checkoutSettings['api_key'])) {
            add_option('woocommerce_pwi_settings', ['enabled' => 'yes']);
        }

        add_option(self::PWI_DEFAULT_FLAG, '1', '', true);
    }

    private static function isOrderTableReady(): bool
    {
        global $wpdb;

        $table = $wpdb->prefix.'iyzico_order';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table));
        $required = ['payment_id', 'order_id', 'total_amount', 'status', 'conversation_id', 'token', 'payment_status'];

        return !array_diff($required, (array) $columns);
    }

    /**
     * Options-row mutex: INSERT IGNORE is atomic, a stale lock is taken over with a compare-and-swap
     * on the value seen, and each holder releases only its own row. Returns the owner value or null.
     */
    private static function acquireDatabaseUpdateLock(): ?string
    {
        global $wpdb;

        $owner = time().':'.wp_generate_password(12, false);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::DB_UPDATE_LOCK,
            $owner
        ));

        if ($inserted) {
            return $owner;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::DB_UPDATE_LOCK
        ));

        if ($current === null || (time() - (int) $current) < self::DB_UPDATE_LOCK_TTL) {
            return null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $stolen = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $owner,
            self::DB_UPDATE_LOCK,
            $current
        ));

        return $stolen === 1 ? $owner : null;
    }

    private static function releaseDatabaseUpdateLock(string $owner): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(
            $wpdb->options,
            ['option_name' => self::DB_UPDATE_LOCK, 'option_value' => $owner],
            ['%s', '%s']
        );
    }

    public function addGateways($methods)
    {
        $methods[] = CheckoutForm::class;
        $methods[] = Pwi::class;

        return $methods;
    }

    public function actionLinks($links): array
    {
        $custom_links = [
            sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=iyzico')),
                esc_html__('Settings', 'iyzico-woocommerce')
            ),
            sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url('https://docs.iyzico.com/'),
                esc_html__('Docs', 'iyzico-woocommerce')
            ),
            sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url('https://iyzico.com/destek/iletisim'),
                esc_html__('Support', 'iyzico-woocommerce')
            ),
        ];

        return array_merge($custom_links, $links);
    }
}
