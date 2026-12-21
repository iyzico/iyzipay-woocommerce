<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;

class GoogleProductsXml
{
    public const CRON_HOOK = 'iyzico_generate_google_products_xml';
    public const ACTIVATION_HOOK = 'iyzico_generate_google_products_xml_activation';
    private const SETTING_KEY = 'google_products_feed';
    private const BATCH_SIZE = 100;

    // Work per request is bounded; the rest of the catalog continues in a follow-up cron event.
    private const MAX_BATCHES_PER_RUN = 20;
    private const RUN_TIME_LIMIT = 15;
    private const CONTINUE_DELAY = 60;
    private const STATE_OPTION = 'iyzico_google_products_feed_state';
    private const STATE_MAX_AGE = 172800; // 2 days: a partial file older than this is rebuilt from scratch.
    private const LOCK_NAME = 'iyzico_lock_google_products_feed';
    private const LOCK_TTL = 300;

    // Feed registration through the merchant's own iyzico API account (off unless the flag is on).
    private const FEED_SETTINGS_PATH = '/v1/shoplist/feed-settings/merchant/integration';
    private const FEED_INTERVAL_MS = 86400000; // iyzico fetches the feed daily, the same as our cron
    private const REGISTERED_OPTION = 'iyzico_google_products_registered';

    private static $budgetStartedAt = null;

    private $siteUrl;
    private $logger;
    private $lockToken = '';
    protected $checkoutSettings;

    public function __construct()
    {
        $this->siteUrl = get_site_url();
        $this->logger = new Logger();
        $this->checkoutSettings = new CheckoutSettings();
    }

    /**
     * Flag for registering the feed URL with iyzico automatically. Off by default: the merchant
     * then enters the feed URL in the iyzico merchant panel themselves and the plugin sends nothing.
     * Turn on with define('IYZICO_FEED_AUTO_REGISTER', true) or the iyzico_feed_auto_register filter.
     */
    public static function isAutoRegisterEnabled(): bool
    {
        $enabled = defined('IYZICO_FEED_AUTO_REGISTER') && true === IYZICO_FEED_AUTO_REGISTER;

        return (bool) apply_filters('iyzico_feed_auto_register', $enabled);
    }

    /**
     * The feed is opt-in: disabled unless the merchant enabled it in the iyzico settings.
     */
    public static function isEnabled(): bool
    {
        $settings = get_option('woocommerce_iyzico_settings', []);

        return is_array($settings) && ($settings[self::SETTING_KEY] ?? 'no') === 'yes';
    }

    /**
     * Schedules or removes the feed cron according to the opt-in setting.
     * Turning the feature off also deletes the published feed file and its state.
     */
    public static function syncSchedule(): void
    {
        if (!self::isEnabled()) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            wp_clear_scheduled_hook(self::ACTIVATION_HOOK);
            self::removeFeed();

            return;
        }

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'daily', self::CRON_HOOK);
        }

        if (!file_exists(self::feedPath()) && !wp_next_scheduled(self::ACTIVATION_HOOK)) {
            wp_schedule_single_event(time() + 5, self::ACTIVATION_HOOK);
        }
    }

    /**
     * Cron callback.
     */
    public static function runScheduled(): void
    {
        if (!self::isEnabled()) {
            self::syncSchedule();

            return;
        }

        try {
            (new self())->generateXml();
        } catch (\Throwable $e) {
            (new Logger())->error('Iyzico Google XML: generation failed - '.$e->getMessage());
        }
    }

    private static function feedDir(): string
    {
        $uploadDir = wp_upload_dir();

        return trailingslashit($uploadDir['basedir']).'iyzico-google-products/';
    }

    private static function feedPath(): string
    {
        return self::feedDir().'google-products.xml';
    }

    private static function removeFeed(): void
    {
        foreach (['google-products.xml', 'google-products.xml.tmp'] as $file) {
            if (file_exists(self::feedDir().$file)) {
                wp_delete_file(self::feedDir().$file);
            }
        }

        delete_option('iyzico_google_products_xml_url');
        delete_option('iyzico_google_products_xml_last_update');
        delete_option('iyzico_google_products_last_sent');
        delete_option('iyzico_google_products_next_send_time');
        delete_option('iyzico_google_products_retry_data');
        delete_option(self::REGISTERED_OPTION);
        delete_option(self::STATE_OPTION);
    }

    /**
     * Generate the Google Products XML feed.
     *
     * Products are read in keyset pages (ID > last seen) and streamed to a temporary file.
     * Each request writes a bounded number of pages; the last ID and the committed byte
     * offset are kept in an option and a follow-up event continues from there. The file is
     * atomically renamed over the published feed only once the whole catalog is written.
     *
     * @return bool True when this run completed and published the feed.
     */
    public function generateXml()
    {
        if (self::$budgetStartedAt === null) {
            self::$budgetStartedAt = microtime(true);
        }

        if (!$this->acquireLock()) {
            // Another request is writing the feed and schedules its own continuation.
            return false;
        }

        $handle = false;
        try {
            $dir = self::feedDir();
            if (!file_exists($dir)) {
                wp_mkdir_p($dir);
            }

            $tmpFile = $dir.'google-products.xml.tmp';
            $state = $this->resumableState($tmpFile);
            if ($state !== null) {
                $handle = $this->openForResume($tmpFile, (int) $state['bytes']);
            }

            if ($handle === false) {
                // A leftover state must never be applied to a freshly started file.
                delete_option(self::STATE_OPTION);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                $handle = fopen($tmpFile, 'wb');
                if ($handle === false) {
                    $this->logger->error('Iyzico Google XML: Failed to open '.$tmpFile.' for writing');

                    return false;
                }

                $this->write($handle, $this->feedHeader());
                $state = ['last_id' => 0];
            }

            $batches = 0;
            do {
                $ids = $this->nextProductIds((int) $state['last_id']);
                if (!empty($ids)) {
                    $this->writeBatch($handle, $ids);
                    $state['last_id'] = (int) end($ids);
                }

                $complete = count($ids) < self::BATCH_SIZE;
                if (!$complete) {
                    $state = $this->commitState($handle, $state);
                }

                if (function_exists('wp_cache_flush_runtime')) {
                    wp_cache_flush_runtime();
                }

                $batches++;
            } while (!$complete && $batches < self::MAX_BATCHES_PER_RUN && $this->hasTimeLeft());

            if (!$complete) {
                if (!wp_next_scheduled(self::ACTIVATION_HOOK)) {
                    wp_schedule_single_event(time() + self::CONTINUE_DELAY, self::ACTIVATION_HOOK);
                }

                return false;
            }

            $this->write($handle, '    </channel>' . "\n" . '</rss>');
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streamed write, WP_Filesystem has no stream API
            $handle = false;

            delete_option(self::STATE_OPTION);
            // A continuation left pending now would only start another full pass.
            wp_clear_scheduled_hook(self::ACTIVATION_HOOK);

            // Atomic swap, so iyzico never fetches a half-written feed.
            if (!rename($tmpFile, self::feedPath())) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                $this->logger->error('Iyzico Google XML: Failed to move XML file to '.self::feedPath());
                wp_delete_file($tmpFile);

                return false;
            }
        } finally {
            if ($handle !== false) {
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            }
            $this->releaseLock();
        }

        $uploadDir = wp_upload_dir();
        update_option('iyzico_google_products_xml_url', $uploadDir['baseurl'].'/iyzico-google-products/google-products.xml', false);
        if (function_exists('wp_set_option_autoload')) {
            // update_option() keeps the old autoload flag when the value is unchanged.
            wp_set_option_autoload('iyzico_google_products_xml_url', false);
        }
        update_option('iyzico_google_products_xml_last_update', current_time('timestamp'), false);

        if (self::isAutoRegisterEnabled()) {
            $this->registerFeedWithIyzico();
        }

        return true;
    }

    private function feedHeader(): string
    {
        $header = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $header .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
        $header .= '    <channel>' . "\n";
        $header .= '        <title>' . $this->cleanXmlContent(get_bloginfo('name')) . ' - Google Products</title>' . "\n";
        $header .= '        <link>' . esc_url($this->siteUrl) . '</link>' . "\n";
        $header .= '        <description>Google Products XML Feed for ' . $this->cleanXmlContent(get_bloginfo('name')) . '</description>' . "\n";
        $header .= '        <lastBuildDate>' . gmdate('r') . '</lastBuildDate>' . "\n";

        return $header;
    }

    /**
     * Next page of published product IDs after $afterId, strictly ordered by ID.
     * Queried directly so third-party ordering filters cannot break the keyset cursor.
     */
    private function nextProductIds(int $afterId): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
            $afterId,
            self::BATCH_SIZE
        ));

        return array_map('intval', (array) $ids);
    }

    /**
     * @param resource $handle
     * @param int[] $ids
     */
    private function writeBatch($handle, array $ids): void
    {
        // Same product query semantics as before (product types, third-party query filters).
        $productIds = wc_get_products([
            'status' => 'publish',
            'include' => $ids,
            'limit' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'ids',
        ]);

        if (empty($productIds)) {
            return;
        }

        if (function_exists('_prime_post_caches')) {
            _prime_post_caches($productIds, true, true);
        }

        $products = [];
        $imageIds = [];
        foreach ($productIds as $id) {
            $product = wc_get_product($id);
            if (!$product || !$product->is_visible()) {
                continue;
            }

            $products[] = $product;
            $imageIds[] = (int) $product->get_image_id();
            foreach ($product->get_gallery_image_ids() as $galleryId) {
                $imageIds[] = (int) $galleryId;
            }
        }

        // One query for the batch's attachments instead of one per wp_get_attachment_url().
        $imageIds = array_values(array_unique(array_filter($imageIds)));
        if (!empty($imageIds) && function_exists('_prime_post_caches')) {
            _prime_post_caches($imageIds, false, true);
        }

        foreach ($products as $product) {
            try {
                $xml = $this->generateProductXml($product);
            } catch (\Throwable $e) {
                // Skip a broken product instead of failing (and endlessly resuming) the whole feed.
                $this->logger->error('Iyzico Google XML: Skipped product '.$product->get_id().' - '.$e->getMessage());
                continue;
            }

            $this->write($handle, $xml);
        }
    }

    /**
     * @param resource $handle
     */
    private function write($handle, string $data): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        if ($data !== '' && fwrite($handle, $data) !== strlen($data)) {
            throw new \RuntimeException('Failed to write the feed file');
        }
    }

    /**
     * Records the last written product ID together with the byte offset it ends at.
     *
     * @param resource $handle
     */
    private function commitState($handle, array $state): array
    {
        fflush($handle);
        $bytes = ftell($handle);
        if ($bytes === false) {
            throw new \RuntimeException('Failed to read the feed file position');
        }

        $state['bytes'] = $bytes;
        $state['updated'] = time();
        update_option(self::STATE_OPTION, $state, false);

        return $state;
    }

    private function resumableState(string $tmpFile): ?array
    {
        $state = get_option(self::STATE_OPTION);
        if (!is_array($state) || !isset($state['last_id'], $state['bytes'], $state['updated'])) {
            return null;
        }

        if ((int) $state['bytes'] <= 0 || (time() - (int) $state['updated']) > self::STATE_MAX_AGE) {
            return null;
        }

        clearstatcache(true, $tmpFile);
        if (!is_file($tmpFile) || filesize($tmpFile) < (int) $state['bytes']) {
            return null;
        }

        return $state;
    }

    /**
     * @return resource|false
     */
    private function openForResume(string $tmpFile, int $bytes)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $handle = fopen($tmpFile, 'r+b');
        if ($handle === false) {
            return false;
        }

        // Drop anything written after the last committed batch (e.g. by a run that died mid-batch).
        if (!ftruncate($handle, $bytes) || fseek($handle, 0, SEEK_END) !== 0) {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

            return false;
        }

        return $handle;
    }

    private function hasTimeLeft(): bool
    {
        return (microtime(true) - self::$budgetStartedAt) < self::RUN_TIME_LIMIT;
    }

    /**
     * Feed-wide mutex on a unique options row (INSERT IGNORE is atomic), so two cron
     * requests never append to the same temporary file.
     */
    private function acquireLock(): bool
    {
        global $wpdb;

        $this->lockToken = time().'|'.wp_generate_password(12, false);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::LOCK_NAME,
            $this->lockToken
        ));

        if ($inserted) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $current = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::LOCK_NAME
        ));
        $lockedAt = (int) explode('|', $current)[0];

        if ($current === '' || (time() - $lockedAt) <= self::LOCK_TTL) {
            $this->lockToken = '';

            return false;
        }

        // Take over a lock left by a run that died; the compare-and-swap lets only one caller win.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $swapped = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $this->lockToken,
            self::LOCK_NAME,
            $current
        ));

        if ($swapped !== 1) {
            $this->lockToken = '';

            return false;
        }

        return true;
    }

    private function releaseLock(): void
    {
        global $wpdb;

        if ($this->lockToken === '') {
            return;
        }

        // Only delete our own lock, never one taken over by another request.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            self::LOCK_NAME,
            $this->lockToken
        ));
        $this->lockToken = '';
    }

    /**
     * Generate XML for a single product
     *
     * @param WC_Product $product
     * @return string
     */
    private function generateProductXml($product)
    {
        if (!$product || !is_object($product)) {
            return '';
        }
        
        $xml = '        <item>' . "\n";
        $xml .= '            <g:id>' . esc_html($product->get_id()) . '</g:id>' . "\n";
        $xml .= '            <g:title>' . $this->cleanXmlContent($product->get_name()) . '</g:title>' . "\n";
        $xml .= '            <g:description>' . $this->cleanXmlContent(wp_strip_all_tags($product->get_description())) . '</g:description>' . "\n";
        $xml .= '            <g:link>' . esc_url($product->get_permalink()) . '</g:link>' . "\n";
        
        // Image link
        $image_id = $product->get_image_id();
        if ($image_id) {
            $image_url = wp_get_attachment_url($image_id);
            $xml .= '            <g:image_link>' . esc_url($image_url) . '</g:image_link>' . "\n";
        }
        
        // Price
        $price = $product->get_price();
        if ($price) {
            $currency = get_woocommerce_currency();
            $xml .= '            <g:price>' . esc_html($price . ' ' . $currency) . '</g:price>' . "\n";
        }
        
        // Sale price
        if ($product->is_on_sale()) {
            $sale_price = $product->get_sale_price();
            if ($sale_price) {
                $currency = get_woocommerce_currency();
                $xml .= '            <g:sale_price>' . esc_html($sale_price . ' ' . $currency) . '</g:sale_price>' . "\n";
            }
        }
        
        // Availability
        $availability = $product->is_in_stock() ? 'in_stock' : 'out_of_stock';
        $xml .= '            <g:availability>' . esc_html($availability) . '</g:availability>' . "\n";
        
        // Condition
        $xml .= '            <g:condition>new</g:condition>' . "\n";
        
        // Brand
        $brand = $this->getProductBrand($product);
        if ($brand) {
            $xml .= '            <g:brand>' . $this->cleanXmlContent($brand) . '</g:brand>' . "\n";
        }
        
        // GTIN
        $gtin = $this->getProductGtin($product);
        if ($gtin) {
            $xml .= '            <g:gtin>' . $this->cleanXmlContent($gtin) . '</g:gtin>' . "\n";
        }
        
        // MPN
        $mpn = $this->getProductMpn($product);
        if ($mpn) {
            $xml .= '            <g:mpn>' . $this->cleanXmlContent($mpn) . '</g:mpn>' . "\n";
        }
        
        // Google Product Category
        $google_category = $this->getProductCategory($product);
        if ($google_category) {
            $xml .= '            <g:google_product_category>' . $this->cleanXmlContent($google_category) . '</g:google_product_category>' . "\n";
        }
        
        // Additional image links
        $gallery_ids = $product->get_gallery_image_ids();
        foreach ($gallery_ids as $gallery_id) {
            $gallery_url = wp_get_attachment_url($gallery_id);
            if ($gallery_url) {
                $xml .= '            <g:additional_image_link>' . esc_url($gallery_url) . '</g:additional_image_link>' . "\n";
            }
        }
        
        $xml .= '        </item>' . "\n";
        
        return $xml;
    }

    /**
     * Get product brand
     *
     * @param WC_Product $product
     * @return string|null
     */
    private function getProductBrand($product)
    {
        try {
            // Try to get brand from product attributes
            $attributes = $product->get_attributes();
            
            if (isset($attributes['brand']) && is_object($attributes['brand'])) {
                $options = $attributes['brand']->get_options();
                if (!empty($options) && is_array($options)) {
                    return is_string($options[0]) ? $options[0] : null;
                }
            }
            
            // Try to get brand from custom field
            $brand = get_post_meta($product->get_id(), '_brand', true);
            if ($brand) {
                return is_string($brand) ? $brand : null;
            }
            
            // Try to get brand from taxonomy
            $brand_terms = get_the_terms($product->get_id(), 'product_brand');
            if ($brand_terms && !is_wp_error($brand_terms) && is_array($brand_terms)) {
                return is_string($brand_terms[0]->name) ? $brand_terms[0]->name : null;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Iyzico Google XML: Error getting brand for product ' . $product->get_id() . ': ' . $e->getMessage());
        }
        
        return null;
    }

    /**
     * Get product GTIN
     *
     * @param WC_Product $product
     * @return string|null
     */
    private function getProductGtin($product)
    {
        try {
            // Try to get GTIN from SKU if it's a valid GTIN
            $sku = $product->get_sku();
            if ($sku && $this->isValidGtin($sku)) {
                return is_string($sku) ? $sku : null;
            }
            
            // Try to get GTIN from custom field
            $gtin = get_post_meta($product->get_id(), '_gtin', true);
            if ($gtin) {
                return is_string($gtin) ? $gtin : null;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Iyzico Google XML: Error getting GTIN for product ' . $product->get_id() . ': ' . $e->getMessage());
        }
        
        return null;
    }

    /**
     * Get product MPN
     *
     * @param WC_Product $product
     * @return string|null
     */
    private function getProductMpn($product)
    {
        try {
            // Try to get MPN from custom field
            $mpn = get_post_meta($product->get_id(), '_mpn', true);
            if ($mpn) {
                return is_string($mpn) ? $mpn : null;
            }
            
            // Use SKU as MPN if no dedicated MPN field
            $sku = $product->get_sku();
            if ($sku) {
                return is_string($sku) ? $sku : null;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Iyzico Google XML: Error getting MPN for product ' . $product->get_id() . ': ' . $e->getMessage());
        }
        
        return null;
    }

    /**
     * Get Google Product Category
     *
     * @param WC_Product $product
     * @return string|null
     */
    private function getProductCategory($product)
    {
        try {
            // Try to get Google category from custom field
            $google_category = get_post_meta($product->get_id(), '_google_product_category', true);
            if ($google_category) {
                return is_string($google_category) ? $google_category : null;
            }
            
            // Map WooCommerce categories to Google categories (basic mapping)
            $categories = get_the_terms($product->get_id(), 'product_cat');
            if ($categories && !is_wp_error($categories) && is_array($categories)) {
                // Basic category mapping - you can expand this
                $category_map = array(
                    'electronics' => 'Electronics',
                    'clothing' => 'Apparel & Accessories',
                    'books' => 'Media > Books',
                    'toys' => 'Toys & Games',
                    'home' => 'Home & Garden',
                    'sports' => 'Sporting Goods'
                );
                
                foreach ($categories as $category) {
                    $slug = $category->slug;
                    if (isset($category_map[$slug])) {
                        return is_string($category_map[$slug]) ? $category_map[$slug] : null;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Iyzico Google XML: Error getting Google category for product ' . $product->get_id() . ': ' . $e->getMessage());
        }
        
        return null;
    }

    /**
     * Clean content for XML compatibility
     *
     * @param string $content
     * @return string
     */
    private function cleanXmlContent($content)
    {
        if (empty($content)) {
            return '';
        }
        
        // HTML entities'leri decode et
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        
        // HTML taglarını temizle
        $content = wp_strip_all_tags($content);
        
        // XML'de sorun çıkarabilecek karakterleri escape et
        $content = str_replace(
            ['&', '<', '>', '"', "'"],
            ['&amp;', '&lt;', '&gt;', '&quot;', '&apos;'],
            $content
        );
        
        // Non-breaking space ve diğer özel karakterleri temizle
        $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $content);
        $content = str_replace(['&nbsp;', '&NBSP;'], ' ', $content);
        
        // Çoklu boşlukları tek boşluğa çevir
        $content = preg_replace('/\s+/', ' ', $content);
        
        // Başındaki ve sonundaki boşlukları temizle
        $content = trim($content);
        
        return $content;
    }

    /**
     * Check if a string is a valid GTIN
     *
     * @param string $gtin
     * @return bool
     */
    private function isValidGtin($gtin)
    {
        // Basic GTIN validation (8, 12, 13, 14 digits)
        return preg_match('/^\d{8}$|^\d{12}$|^\d{13}$|^\d{14}$/', $gtin);
    }

    /**
     * Send XML URL to remote server
     */
    /**
     * Registers the feed URL with iyzico (POST /v1/shoplist/feed-settings/merchant/integration on the
     * configured iyzico API host, signed with the merchant's API keys). Only the feed URL and the
     * fetch interval are sent, and only when they changed since the last successful call; a failed
     * call is retried on the next daily run.
     */
    private function registerFeedWithIyzico(): void
    {
        $xmlUrl = (string) get_option('iyzico_google_products_xml_url', '');
        $apiKey = (string) $this->checkoutSettings->findByKey('api_key');
        $secretKey = (string) $this->checkoutSettings->findByKey('secret_key');

        if ($xmlUrl === '' || $apiKey === '' || $secretKey === '') {
            return;
        }

        $baseUrl = $this->checkoutSettings->getApiBaseUrl();
        $fingerprint = md5($baseUrl.'|'.$apiKey.'|'.$xmlUrl.'|'.self::FEED_INTERVAL_MS);
        if (get_option(self::REGISTERED_OPTION) === $fingerprint) {
            return;
        }

        $body = (string) wp_json_encode([
            'xmlUrl' => $xmlUrl,
            'timeInterval' => self::FEED_INTERVAL_MS,
        ], JSON_UNESCAPED_SLASHES);

        $response = wp_remote_post($baseUrl.self::FEED_SETTINGS_PATH, [
            'timeout' => 20,
            'headers' => array_merge(
                ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                self::authorizationHeaders(self::FEED_SETTINGS_PATH, $body, $apiKey, $secretKey)
            ),
            'body' => $body,
        ]);

        if (is_wp_error($response)) {
            $this->logger->error('Iyzico Google XML: feed registration failed: '.$response->get_error_message());

            return;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $result = json_decode((string) wp_remote_retrieve_body($response), true);
        $status = is_array($result) ? strtolower((string) ($result['status'] ?? '')) : '';

        if ($code >= 200 && $code < 300 && $status !== 'failure') {
            update_option(self::REGISTERED_OPTION, $fingerprint, false);

            return;
        }

        $error = is_array($result) ? (string) ($result['errorMessage'] ?? $result['message'] ?? '') : '';
        $this->logger->error(sprintf('Iyzico Google XML: feed registration rejected (HTTP %d) %s', $code, $error));
    }

    /**
     * IYZWSv2 header, as the iyzipay SDK builds it: HMAC-SHA256 over random key + path + JSON body.
     *
     * @return array<string, string>
     */
    private static function authorizationHeaders(string $path, string $body, string $apiKey, string $secretKey): array
    {
        $randomKey = wp_generate_password(16, false);
        $signature = bin2hex(hash_hmac('sha256', $randomKey.$path.$body, $secretKey, true));

        return [
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- iyzico's auth format
            'Authorization' => 'IYZWSv2 '.base64_encode('apiKey:'.$apiKey.'&randomKey:'.$randomKey.'&signature:'.$signature),
            'x-iyzi-rnd' => $randomKey,
        ];
    }

    /**
     * Get XML file URL
     *
     * @return string
     */
    public function getXmlUrl()
    {
        return get_option('iyzico_google_products_xml_url', '');
    }
}
