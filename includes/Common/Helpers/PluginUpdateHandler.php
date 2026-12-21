<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

class PluginUpdateHandler
{
    /**
     * Re-sync the opt-in product feed schedule after this plugin is updated.
     */
    public static function handlePluginUpdate($upgrader, $hook_extra)
    {
        // Sadece plugin güncellemelerini kontrol et
        if (!isset($hook_extra['action']) || $hook_extra['action'] !== 'update') {
            return;
        }

        if (!isset($hook_extra['type']) || $hook_extra['type'] !== 'plugin') {
            return;
        }

        // Sadece bu eklentinin güncellendiğini kontrol et
        $plugin_file = plugin_basename(IYZICO_PLUGIN_BASEFILE);
        if (!isset($hook_extra['plugins']) || !in_array($plugin_file, (array) $hook_extra['plugins'], true)) {
            return;
        }

        try {
            // Feed yalnızca ayarlardan açıkça izin verildiyse planlanır, aksi halde temizlenir.
            GoogleProductsXml::syncSchedule();
        } catch (\Throwable $e) {
            (new Logger())->error('Iyzico Plugin Update: feed schedule sync failed - '.$e->getMessage());
        }
    }
}
