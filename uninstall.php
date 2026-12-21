<?php

/**
 * iyzico WooCommerce uninstall routine.
 *
 * Runs only when the plugin is deleted from the Plugins screen (never on deactivation).
 * Settings, tables, cron events and uploads are stored per site, so on multisite every
 * site of the network is cleaned, not only the one uninstall.php runs in.
 *
 * Payment records (wp_iyzico_order) are needed for refunds and webhook lookups, so they are
 * kept by default, together with the legacy wp_iyzico_card table if an older version created
 * it. To remove them as well, add the following line to wp-config.php before deleting the plugin:
 *
 *     define('IYZICO_REMOVE_ALL_DATA', true);
 *
 * On multisite this also drops the iyzico tables that sites already deleted from the network left behind.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

$iyzicoRemoveAllData = defined('IYZICO_REMOVE_ALL_DATA') && true === IYZICO_REMOVE_ALL_DATA;

/**
 * WP_Filesystem for removing the plugin's (by then empty) folders; null when it needs credentials.
 *
 * @return WP_Filesystem_Base|null
 */
function iyzicoUninstallFilesystem()
{
    global $wp_filesystem;

    if (empty($wp_filesystem)) {
        require_once ABSPATH.'wp-admin/includes/file.php';
        WP_Filesystem();
    }

    return empty($wp_filesystem) ? null : $wp_filesystem;
}

/*
 * Logs are written through WooCommerce's logger (sources "iyzico" and "iyzico-webhook") and expire
 * with WooCommerce's log retention. Folders written by older versions (uploads/iyzico-logs-<hash>/,
 * globbed so a folder created under older salts is removed too, and the plugin's log_files/) are
 * always deleted. Symlinks are never followed (a link inside is removed as a link).
 */
$iyzicoDeleteTree = function ($dir) use (&$iyzicoDeleteTree) {
    if (is_link($dir) || !is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = untrailingslashit($dir).'/'.$entry;
        if (is_dir($path) && !is_link($path)) {
            $iyzicoDeleteTree($path);
        } else {
            wp_delete_file($path);
        }
    }

    $iyzicoFilesystem = iyzicoUninstallFilesystem();
    if ($iyzicoFilesystem) {
        $iyzicoFilesystem->rmdir($dir);
    }
};

// Cleans the current site: $wpdb->prefix, $wpdb->options, cron and wp_upload_dir() follow switch_to_blog().
$iyzicoUninstallSite = function () use ($iyzicoRemoveAllData, $iyzicoDeleteTree) {
    global $wpdb;

    wp_clear_scheduled_hook('iyzico_generate_google_products_xml');
    wp_clear_scheduled_hook('iyzico_generate_google_products_xml_activation');
    wp_clear_scheduled_hook('iyzico_db_update');
    // Payment re-checks carry arguments, which wp_clear_scheduled_hook() without arguments does not match.
    wp_unschedule_hook('iyzico_recheck_payment');

    // Runtime / feed state that is safe to remove on uninstall.
    $runtimeOptions = [
        'iyzico_overlay_position',
        'iyzico_thank_you',
        'init_active_webhook_url',
        'iyzico_google_products_xml_url',
        'iyzico_google_products_xml_last_update',
        'iyzico_google_products_last_sent',
        'iyzico_google_products_next_send_time',
        'iyzico_google_products_retry_data',
        'iyzico_google_products_registered',
        'iyzico_google_products_feed_state',
        'iyzico_db_update_lock', // schema migration lock (not covered by the iyzico_lock_ cleanup below)
        'iyzico_legacy_logs_deleted',
    ];

    foreach ($runtimeOptions as $option) {
        delete_option($option);
    }

    delete_transient('iyzico_tls_check_failed');
    delete_transient('iyzico_legacy_logs_deleted');

    // No year/month folder is created just to resolve the path.
    $uploadDir = wp_upload_dir(null, false);
    $feedDir = trailingslashit($uploadDir['basedir']).'iyzico-google-products';
    // A symlinked feed folder is left alone: following it would delete files outside uploads.
    if (!is_link($feedDir) && is_dir($feedDir)) {
        foreach ((array) glob($feedDir.'/*') as $file) {
            if (!is_link($file) && is_file($file)) {
                wp_delete_file($file);
            }
        }
        $iyzicoFilesystem = iyzicoUninstallFilesystem();
        if ($iyzicoFilesystem) {
            $iyzicoFilesystem->rmdir($feedDir);
        }
    }

    foreach ((array) glob(trailingslashit($uploadDir['basedir']).'iyzico-logs-*') as $logDir) {
        if (is_string($logDir) && preg_match('/^iyzico-logs-[A-Za-z0-9]{16}$/', basename($logDir))) {
            $iyzicoDeleteTree($logDir);
        }
    }

    // Stale payment-processing and feed-generation locks.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'iyzico\\_lock\\_%'");

    if (!$iyzicoRemoveAllData) {
        return;
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}iyzico_order");
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}iyzico_card");
    // phpcs:enable

    $allOptions = [
        'woocommerce_iyzico_settings',
        'woocommerce_pwi_settings',
        'woocommerce_iyzico_pwi_settings', // legacy gateway id 'iyzico_pwi'
        // Buyer Protection shop id: only refetched on a settings save, so it is kept as long as the settings are.
        'iyzico_overlay_token',
        'iyzico_db_version',
        // Describes rows of wp_iyzico_order; removed with that table. 3.5.x drops the table without it, so DatabaseManager lowers a ceiling left above the table's rows.
        'iyzico_legacy_row_ceiling',
        'iyzico_pwi_default_migrated',
        'iyzicoWebhookUrlKey',
        'iyziTLS',
    ];

    foreach ($allOptions as $option) {
        delete_option($option);
    }

};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $iyzicoSiteId) {
        switch_to_blog((int) $iyzicoSiteId);
        $iyzicoUninstallSite();
        restore_current_blog();
    }

    /*
     * Deleting a site drops only the tables the wpmu_drop_tables filter lists, so a site deleted while the
     * plugin did not add its tables there left {base_prefix}{N}_iyzico_order/_card behind; get_sites() no
     * longer returns it, so the loop above cannot reach them. A table is dropped only when that site's own
     * {base_prefix}{N}_options table is gone too: tables of a live site (or of another install sharing the
     * database) are never touched.
     */
    if ($iyzicoRemoveAllData) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
        $iyzicoTables = $wpdb->get_col(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix).'%'.$wpdb->esc_like('_iyzico_').'%')
        );

        foreach ((array) $iyzicoTables as $iyzicoTable) {
            // The site prefix is taken from the name the server returned, so its case matches the options table's.
            $iyzicoPattern = '/^('.preg_quote($wpdb->base_prefix, '/').'([1-9][0-9]*)_)iyzico_(?:order|card)$/i';
            if (!preg_match($iyzicoPattern, (string) $iyzicoTable, $iyzicoMatch) || (int) $iyzicoMatch[2] < 2) {
                continue; // site 1 uses the bare base prefix and was handled above
            }

            $iyzicoOptionsTable = $wpdb->get_var(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($iyzicoMatch[1].'options'))
            );
            if ($iyzicoOptionsTable !== null) {
                continue;
            }

            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $iyzicoTable));
        }
        // phpcs:enable
    }
} else {
    $iyzicoUninstallSite();
}

$iyzicoDeleteTree(__DIR__.'/log_files');
