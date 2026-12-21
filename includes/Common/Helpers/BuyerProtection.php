<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;

class BuyerProtection
{
    /** Positions that load the widget script. */
    private const SCRIPT_POSITIONS = ['bottomLeft', 'bottomRight', 'onlyOverlayScript', 'onlyProductDetailScript'];

    /** Positions that show the page overlay. */
    private const OVERLAY_POSITIONS = ['bottomLeft', 'bottomRight', 'onlyOverlayScript'];

    /** Positions that show the product detail widget. */
    private const PRODUCT_DETAIL_POSITIONS = ['bottomLeft', 'bottomRight', 'onlyProductDetailScript'];

    /**
     * The widget only needs assets/markup when a logo position is configured, and by default
     * only on WooCommerce pages (shop, product, cart, checkout, account) so the third-party
     * script is not loaded site-wide. The iyzico_buyer_protection_enabled filter overrides it.
     * Uses conditional tags, so call it once the query is parsed (the 'wp' action).
     */
    public static function isEnabled(): bool
    {
        $enabled = false;
        if (self::isWooCommercePage()) {
            $checkoutSettings = new CheckoutSettings();
            $position = $checkoutSettings->findByKey('overlay_script');
            $enabled = in_array($position, self::SCRIPT_POSITIONS, true);
        }

        return (bool) apply_filters('iyzico_buyer_protection_enabled', $enabled);
    }

    private static function isWooCommercePage(): bool
    {
        return (function_exists('is_woocommerce') && is_woocommerce())
            || (function_exists('is_cart') && is_cart())
            || (function_exists('is_checkout') && is_checkout())
            || (function_exists('is_account_page') && is_account_page());
    }

    public static function iyzicoOverlayScriptMobileCss()
    {
        echo '<style>
	                @media screen and (max-width: 380px) {
                        ._1xrVL7npYN5CKybp32heXk {
		                    position: fixed;
			                bottom: 0!important;
    		                top: unset;
    		                left: 0;
    		                width: 100%;
                        }
                    }
	            </style>';
    }

    public function enqueue_iyzico_overlay_script()
    {
        $checkoutSettings = new CheckoutSettings();
        $token = get_option('iyzico_overlay_token');
        $position = $checkoutSettings->findByKey('overlay_script');

        if (in_array($position, self::SCRIPT_POSITIONS, true)) {
            // The script takes left/right; the product-detail-only setting is passed as is.
            $scriptPosition = $position;
            if (in_array($position, ['bottomLeft', 'onlyOverlayScript'], true)) {
                $scriptPosition = 'left';
            } elseif ($position === 'bottomRight') {
                $scriptPosition = 'right';
            }

            // Register first: wp_add_inline_script() silently drops data for an unknown handle.
            wp_enqueue_script(
                'iyzico-overlay-script',
                'https://cdn.iyzipay.com/buyer-protection/iyzico-bpo.js',
                [],
                IYZICO_PLUGIN_VERSION,
                true
            );

            wp_add_inline_script(
                'iyzico-overlay-script',
                "window.iyz = { token: '" . esc_js($token) . "', position: '" . esc_js($scriptPosition) . "', ideaSoft: false, pwi: true };",
                'before'
            );
        }
    }

    /**
     * Add Buyer Protection div elements to the page
     */
    public static function add_buyer_protection_divs()
    {
        $checkoutSettings = new CheckoutSettings();
        $position = $checkoutSettings->findByKey('overlay_script');
        $logoUrl = null;

        if (!in_array($position, self::OVERLAY_POSITIONS, true)) {
            return;
        }

        if (has_custom_logo()) {
            $custom_logo_id = get_theme_mod('custom_logo');
            if ($custom_logo_id) {
                $logo_data = wp_get_attachment_image_src($custom_logo_id, 'full');
                if ($logo_data) {
                    $logoUrl = $logo_data[0]; // This is the URL
                }
            }
        }
    
        // Build attributes
        $attributes = '';

        if ($position === 'bottomLeft' || $position === 'bottomRight') {

            if ($position === 'bottomLeft') {
                $position = 'left';
            } else {
                $position = 'right';
            }

            $attributes .= ' data-position="' . esc_attr($position) . '"';
        }

        if ($logoUrl !== null) {
            $attributes .= ' data-merchant-logo-url="' . esc_url($logoUrl) . '"';
        }

        // Echo single div with all attributes (each attribute value is escaped above)
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<div id="iyzico-bpo1" data-widget data-type="page-overlay"' . $attributes . '></div>';
    }

    /**
     * Add Buyer Protection div for product detail pages
     */
    public static function add_product_detail_div()
    {
        $checkoutSettings = new CheckoutSettings();
        $position = $checkoutSettings->findByKey('overlay_script');

        if (in_array($position, self::PRODUCT_DETAIL_POSITIONS, true)) {
            echo '<div id="iyzico-bpo2" style="margin-top: 10px;" data-widget data-type="product-detail"></div>';
        }
    }
}