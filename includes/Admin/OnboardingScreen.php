<?php

namespace Iyzico\IyzipayWoocommerce\Admin;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;

/**
 * First-run setup screen (ported from 3.5.28): enter existing API keys, or go to iyzico to apply.
 * The keys and the environment are administrator-only, like the gateway settings page, and the
 * environment can only be one of the two iyzico API hosts.
 */
class OnboardingScreen
{
    public const PAGE_SLUG = 'iyzico-onboarding';
    public const SAVE_ACTION = 'iyzico_save_onboarding';
    public const CAPABILITY = 'manage_options';
    public const REDIRECT_TRANSIENT = 'iyzico_onboarding_redirect';
    private const STYLE_HANDLE = 'iyzico-onboarding';
    private const APPLY_URL = 'https://www.iyzico.com/isim-icin/hesap-olustur';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerPage']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStyles']);
        add_action('admin_post_'.self::SAVE_ACTION, [$this, 'save']);
        add_action('admin_init', [$this, 'maybeRedirectAfterActivation']);
    }

    /**
     * Hidden page: reached after activation or from the welcome screen links.
     */
    public function registerPage(): void
    {
        // Registered under options.php so it has a page title but no menu entry.
        add_submenu_page(
            'options.php',
            __('iyzico Onboarding', 'iyzico-woocommerce'),
            __('iyzico Onboarding', 'iyzico-woocommerce'),
            self::CAPABILITY,
            self::PAGE_SLUG,
            [$this, 'render']
        );
    }

    public function enqueueStyles(string $hookSuffix): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the page.
        if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== self::PAGE_SLUG) {
            return;
        }

        wp_register_style(self::STYLE_HANDLE, false, [], IYZICO_PLUGIN_VERSION);
        wp_enqueue_style(self::STYLE_HANDLE);
        wp_add_inline_style(self::STYLE_HANDLE, '
            .iyzico-onboarding-wrap{max-width:800px;margin:50px auto;padding:20px}
            .iyzico-onboarding-header{text-align:center;margin-bottom:40px}
            .iyzico-onboarding-header img{max-width:250px;height:auto}
            .iyzico-onboarding-header h1{margin-top:20px;font-size:28px;color:#23282d}
            .iyzico-onboarding-header p{font-size:16px;color:#666}
            .iyzico-option-cards{display:flex;gap:20px;margin:40px 0}
            .iyzico-option-card{flex:1;background:#fff;border:2px solid #ddd;border-radius:8px;padding:30px;text-align:center;text-decoration:none;color:inherit;transition:all .3s ease}
            .iyzico-option-card:hover{border-color:#0073aa;box-shadow:0 4px 12px rgba(0,115,170,.1);transform:translateY(-2px)}
            .iyzico-option-card h2{margin:20px 0 10px;font-size:20px;color:#23282d}
            .iyzico-option-card p{color:#666;font-size:14px}
            .iyzico-option-card .dashicons{font-size:48px;width:48px;height:48px;color:#0073aa}
            .iyzico-form-wrap{background:#fff;border:1px solid #ddd;border-radius:8px;padding:40px;margin:20px 0}
            .iyzico-form-wrap h2{margin-top:0;margin-bottom:30px;font-size:24px}
            .iyzico-form-row{margin-bottom:20px}
            .iyzico-form-row label{display:block;margin-bottom:8px;font-weight:600;color:#23282d}
            .iyzico-form-row input,.iyzico-form-row select{width:100%;padding:10px;font-size:14px;border:1px solid #ddd;border-radius:4px}
            .iyzico-form-row .description{font-size:13px;color:#666;margin-top:5px}
            .iyzico-form-actions{margin-top:30px;display:flex;gap:10px}
            .iyzico-btn{padding:12px 24px;font-size:14px;border-radius:4px;cursor:pointer;text-decoration:none;display:inline-block;border:none}
            .iyzico-btn-primary{background:#0073aa;color:#fff}
            .iyzico-btn-primary:hover{background:#005a87;color:#fff}
            .iyzico-btn-secondary{background:#f7f7f7;color:#555;border:1px solid #ddd}
            .iyzico-btn-secondary:hover{background:#e9e9e9}
            .iyzico-message{padding:12px 20px;margin:20px 0;border-radius:4px;background:#f8d7da;border:1px solid #f5c6cb;color:#721c24}
            @media (max-width:768px){.iyzico-option-cards{flex-direction:column}}
        ');
    }

    public function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'iyzico-woocommerce'), '', ['response' => 403]);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the step.
        $step = isset($_GET['step']) ? sanitize_key(wp_unslash($_GET['step'])) : 'welcome';
        $logoUrl = IYZICO_PLUGIN_URL.'/assets/images/iyzico_logo.png';
        ?>
        <div class="wrap iyzico-onboarding-wrap">
            <div class="iyzico-onboarding-header">
                <img src="<?php echo esc_url($logoUrl); ?>" alt="<?php esc_attr_e('iyzico Logo', 'iyzico-woocommerce'); ?>">
                <?php if ($step !== 'api-keys') : ?>
                    <h1><?php esc_html_e('Welcome to iyzico for WooCommerce!', 'iyzico-woocommerce'); ?></h1>
                    <p><?php esc_html_e('Let\'s get you started with accepting payments', 'iyzico-woocommerce'); ?></p>
                <?php endif; ?>
            </div>
            <div id="iyzico-onboarding-content">
                <?php
                if ($step === 'api-keys') {
                    $this->renderApiKeysForm();
                } else {
                    $this->renderWelcomeScreen();
                }
                ?>
            </div>
        </div>
        <?php
    }

    private function renderWelcomeScreen(): void
    {
        $apiKeysUrl = add_query_arg('step', 'api-keys', self::pageUrl());
        ?>
        <div class="iyzico-option-cards">
            <a href="<?php echo esc_url($apiKeysUrl); ?>" class="iyzico-option-card">
                <span class="dashicons dashicons-admin-network"></span>
                <h2><?php esc_html_e('I Have API Keys', 'iyzico-woocommerce'); ?></h2>
                <p><?php esc_html_e('Configure your existing iyzico API credentials', 'iyzico-woocommerce'); ?></p>
            </a>
            <a href="<?php echo esc_url(self::APPLY_URL); ?>" class="iyzico-option-card" target="_blank" rel="noopener noreferrer">
                <span class="dashicons dashicons-edit"></span>
                <h2><?php esc_html_e('I Want to Apply', 'iyzico-woocommerce'); ?></h2>
                <p><?php esc_html_e('Apply for a new iyzico merchant account', 'iyzico-woocommerce'); ?></p>
            </a>
        </div>
        <div class="iyzico-form-actions" style="margin-top: 40px; justify-content: center;">
            <a href="<?php echo esc_url(self::settingsUrl()); ?>" class="iyzico-btn iyzico-btn-secondary"><?php esc_html_e('Skip Setup', 'iyzico-woocommerce'); ?></a>
        </div>
        <?php
    }

    private function renderApiKeysForm(): void
    {
        $error = get_transient(self::errorTransient());
        if ($error !== false) {
            delete_transient(self::errorTransient());
        }
        ?>
        <div class="iyzico-form-wrap">
            <h2><?php esc_html_e('Configure API Keys', 'iyzico-woocommerce'); ?></h2>
            <?php if (is_string($error) && $error !== '') : ?>
                <div class="iyzico-message" role="alert"><?php echo esc_html($error); ?></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" autocomplete="off">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE_ACTION); ?>">
                <?php wp_nonce_field(self::SAVE_ACTION); ?>
                <div class="iyzico-form-row">
                    <label for="api_type"><?php esc_html_e('Environment', 'iyzico-woocommerce'); ?> <span style="color: red;">*</span></label>
                    <select name="api_type" id="api_type" required>
                        <option value="<?php echo esc_attr(CheckoutSettings::SANDBOX_API_HOST); ?>"><?php esc_html_e('Sandbox / Test', 'iyzico-woocommerce'); ?></option>
                        <option value="<?php echo esc_attr(CheckoutSettings::LIVE_API_HOST); ?>"><?php esc_html_e('Live', 'iyzico-woocommerce'); ?></option>
                    </select>
                </div>
                <div class="iyzico-form-row">
                    <label for="api_key"><?php esc_html_e('API Key', 'iyzico-woocommerce'); ?> <span style="color: red;">*</span></label>
                    <input type="text" name="api_key" id="api_key" required autocomplete="off" />
                    <p class="description"><?php esc_html_e('Enter your iyzico API Key', 'iyzico-woocommerce'); ?></p>
                </div>
                <div class="iyzico-form-row">
                    <label for="secret_key"><?php esc_html_e('Secret Key', 'iyzico-woocommerce'); ?> <span style="color: red;">*</span></label>
                    <input type="password" name="secret_key" id="secret_key" required autocomplete="new-password" />
                    <p class="description"><?php esc_html_e('Enter your iyzico Secret Key', 'iyzico-woocommerce'); ?></p>
                </div>
                <div class="iyzico-form-actions">
                    <a href="<?php echo esc_url(self::pageUrl()); ?>" class="iyzico-btn iyzico-btn-secondary"><?php esc_html_e('Back', 'iyzico-woocommerce'); ?></a>
                    <a href="<?php echo esc_url(self::settingsUrl()); ?>" class="iyzico-btn iyzico-btn-secondary"><?php esc_html_e('Skip', 'iyzico-woocommerce'); ?></a>
                    <button type="submit" class="iyzico-btn iyzico-btn-primary"><?php esc_html_e('Save Settings', 'iyzico-woocommerce'); ?></button>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * admin-post handler: administrator only, nonce checked, environment limited to iyzico hosts.
     */
    public function save(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'iyzico-woocommerce'), '', ['response' => 403]);
        }

        check_admin_referer(self::SAVE_ACTION);

        $apiType = isset($_POST['api_type']) ? sanitize_text_field(wp_unslash($_POST['api_type'])) : '';
        $apiKey = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
        $secretKey = isset($_POST['secret_key']) ? trim(sanitize_text_field(wp_unslash($_POST['secret_key']))) : '';

        if ($apiKey === '' || $secretKey === '' || !CheckoutSettings::isApiHost($apiType)) {
            set_transient(self::errorTransient(), __('Please fill in all required fields.', 'iyzico-woocommerce'), MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg('step', 'api-keys', self::pageUrl()));
            exit;
        }

        $settings = get_option('woocommerce_iyzico_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $settings['api_key'] = $apiKey;
        $settings['secret_key'] = $secretKey;
        $settings['api_type'] = $apiType;
        $settings['enabled'] = 'yes';
        update_option('woocommerce_iyzico_settings', $settings);

        wp_safe_redirect(self::settingsUrl());
        exit;
    }

    /**
     * After a single activation of a store with no API keys yet, open the setup screen once.
     */
    public function maybeRedirectAfterActivation(): void
    {
        if (!get_transient(self::REDIRECT_TRANSIENT)) {
            return;
        }

        delete_transient(self::REDIRECT_TRANSIENT);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the activation screen.
        if (wp_doing_ajax() || is_network_admin() || isset($_GET['activate-multi']) || !current_user_can(self::CAPABILITY)) {
            return;
        }

        $settings = get_option('woocommerce_iyzico_settings', []);
        if (is_array($settings) && !empty($settings['api_key'])) {
            return;
        }

        wp_safe_redirect(self::pageUrl());
        exit;
    }

    private static function pageUrl(): string
    {
        return admin_url('admin.php?page='.self::PAGE_SLUG);
    }

    private static function settingsUrl(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=iyzico');
    }

    private static function errorTransient(): string
    {
        return 'iyzico_onboarding_error_'.get_current_user_id();
    }
}
