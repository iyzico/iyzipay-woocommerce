<?php

namespace Iyzico\IyzipayWoocommerce\Common\Hooks;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutForm;
use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;
use Iyzico\IyzipayWoocommerce\Checkout\CheckoutView;
use Iyzico\IyzipayWoocommerce\Common\Helpers\BuyerProtection;
use Iyzico\IyzipayWoocommerce\Common\Helpers\PaymentProcessor;
use Iyzico\IyzipayWoocommerce\Common\Helpers\WebhookHelper;
use WP_REST_Request;
use WP_REST_Response;

class PublicHooks
{
    private $checkoutForm = null;
    private $buyerProtection = null;
    private $webhookHelper = null;

    public function register()
    {
        add_action('rest_api_init', function () {
            $this->getWebhookHelper()->addRoute();
        });

        // The WooCommerce REST API reads and writes gateway settings without the settings page's
        // validators, so the secret and the credentials are guarded here as well.
        add_filter('woocommerce_rest_prepare_payment_gateway', [$this, 'hideSecretKeyInRestResponse'], 10, 2);
        add_filter('rest_request_after_callbacks', [$this, 'hideSecretKeyInSettingsResponse'], 10, 3);
        add_filter('pre_update_option_woocommerce_iyzico_settings', [$this, 'protectCredentials'], 10, 2);

        // "Payment form loaded" order note (both logged-in and guest customers).
        add_action('wp_ajax_'.CheckoutView::IFRAME_LOADED_ACTION, [$this, 'handleIframeLoaded']);
        add_action('wp_ajax_nopriv_'.CheckoutView::IFRAME_LOADED_ACTION, [$this, 'handleIframeLoaded']);

        add_action('woocommerce_receipt_iyzico', function ($orderId) {
            $this->getCheckoutForm()->load_form();
            $this->getCheckoutForm()->checkout_form($orderId);
        });

        // WooCommerce fires this for every ?wc-api= value; build the gateway only for iyzico's callback.
        add_action('woocommerce_api_request', function () {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (isset($_GET['wc-api']) && $_GET['wc-api'] === 'iyzipay') {
                $this->getCheckoutForm()->handle_api_request();
            }
        });

        // The failure message becomes a WooCommerce notice before the page renders, so the classic checkout,
        // the Checkout block (Store Notices block) and the empty-cart redirect to the cart page all show it.
        // Priority 5 runs before wc_template_redirect(). Same condition as CheckoutForm::display_errors(),
        // checked first so a normal checkout view builds nothing. Only the redirect's GET view shows it:
        // the order-pay form posts back to the same URL, and WooCommerce reports that attempt's own error.
        add_action('template_redirect', function () {
            if (isset($_SERVER['REQUEST_METHOD']) && strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'POST') {
                return;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (!isset($_GET['payment']) || $_GET['payment'] !== 'failed' || !function_exists('WC') || WC()->session === null) {
                return;
            }

            if (is_checkout() && !is_wc_endpoint_url('order-received')) {
                $this->getCheckoutForm()->display_errors();
            }
        }, 5);

        // "Still confirming" line on the thank-you page (classic template and order confirmation
        // block both fire these). Returns at once unless the callback flagged the order.
        add_action('woocommerce_thankyou_iyzico', [PaymentProcessor::class, 'renderUnconfirmedNotice']);
        add_action('woocommerce_thankyou_pwi', [PaymentProcessor::class, 'renderUnconfirmedNotice']);

        // Re-checks of a callback result iyzico could not confirm yet (WP-Cron), and the guard that
        // keeps WooCommerce from cancelling such an order as unpaid meanwhile. Registered on every
        // request so WP-Cron and Action Scheduler runs find them.
        add_action(PaymentProcessor::RECHECK_HOOK, [PaymentProcessor::class, 'recheckPayment'], 10, 3);
        add_filter('woocommerce_cancel_unpaid_order', [PaymentProcessor::class, 'keepUnconfirmedOrder'], 10, 2);

        // Classic themes have no Store Notices block: the Checkout block prints the notices still pending.
        add_filter('render_block_woocommerce/checkout', function ($content) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (!isset($_GET['payment']) || $_GET['payment'] !== 'failed' || !function_exists('wc_print_notices') || WC()->session === null) {
                return $content;
            }

            if (wc_notice_count() > 0) {
                $content = '<div class="woocommerce">'.wc_print_notices(true).'</div>'.$content;
            }

            return $content;
        });

        // Buyer protection widget: hooks are only attached when the widget is enabled.
        add_action('wp', function () {
            if (is_admin() || !BuyerProtection::isEnabled()) {
                return;
            }

            add_action('wp_footer', function () {
                $this->getBuyerProtection()->iyzicoOverlayScriptMobileCss();
                $this->getBuyerProtection()->add_buyer_protection_divs();
            });

            add_action('wp_enqueue_scripts', function () {
                $this->getBuyerProtection()->enqueue_iyzico_overlay_script();
            });

            // Add buyer protection div for product detail pages
            add_action('woocommerce_after_add_to_cart_button', function () {
                $this->getBuyerProtection()->add_product_detail_div();
            });
        });
    }

    /**
     * wc/v2 and wc/v3 payment_gateways responses never carry the stored secret key.
     */
    public function hideSecretKeyInRestResponse($response, $gateway)
    {
        if (!$response instanceof WP_REST_Response || !is_object($gateway) || !isset($gateway->id) || $gateway->id !== 'iyzico') {
            return $response;
        }

        $data = $response->get_data();

        if (isset($data['settings']['secret_key']['value'])) {
            $data['settings']['secret_key']['value'] = '';
            $response->set_data($data);
        }

        return $response;
    }

    /**
     * wc/v4 settings/payment-gateways responses (GET and PUT) never carry the stored secret key either:
     * that controller builds them without the filter above. This filter also runs for rest_do_request()
     * and preloaded requests. WordPress matches routes case-insensitively, hence the "i" flag.
     */
    public function hideSecretKeyInSettingsResponse($response, $handler, $request)
    {
        if (!$response instanceof WP_REST_Response || !$request instanceof WP_REST_Request
            || !preg_match('#^/wc/v\d+/settings/payment-gateways/iyzico/?$#i', (string) $request->get_route())) {
            return $response;
        }

        $data = $response->get_data();

        if (is_array($data) && isset($data['values']['secret_key'])) {
            $data['values']['secret_key'] = '';
            $response->set_data($data);
        }

        return $response;
    }

    /**
     * Applies to every writer of the iyzico settings (settings page, WooCommerce REST API): only
     * administrators change the API host and credentials, and a blank secret keeps the saved one.
     */
    public function protectCredentials($value, $oldValue)
    {
        if (!is_array($value)) {
            return $value;
        }

        $oldValue = is_array($oldValue) ? $oldValue : [];

        if (is_user_logged_in() && !current_user_can('manage_options')) {
            foreach (['api_key', 'secret_key'] as $key) {
                if (array_key_exists($key, $oldValue)) {
                    $value[$key] = $oldValue[$key];
                } else {
                    unset($value[$key]);
                }
            }

            // A host stored before the setting was validated is not written back (H5).
            $value['api_type'] = CheckoutSettings::isApiHost($oldValue['api_type'] ?? null)
                ? $oldValue['api_type']
                : CheckoutSettings::SANDBOX_API_HOST;
        }

        if ((string) ($value['secret_key'] ?? '') === '' && (string) ($oldValue['secret_key'] ?? '') !== '') {
            $value['secret_key'] = $oldValue['secret_key'];
        }

        return $value;
    }

    private function getWebhookHelper()
    {
        if ($this->webhookHelper === null) {
            $this->webhookHelper = new WebhookHelper();
        }
        return $this->webhookHelper;
    }

    private function getCheckoutForm()
    {
        if ($this->checkoutForm === null) {
            $this->checkoutForm = new CheckoutForm();
        }
        return $this->checkoutForm;
    }

    /**
     * The order-pay page reports that iyzico's form finished loading. A guest's nonce is the same
     * for every visitor, so the order is bound by its order key: only the customer holding the
     * order-pay link can add the note, to an unpaid iyzico order, at most once a minute.
     */
    public function handleIframeLoaded(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just below.
        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        if (!wp_verify_nonce($nonce, CheckoutView::IFRAME_LOADED_ACTION)) {
            wp_die('', '', ['response' => 403]);
        }

        $orderId = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $orderKey = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
        $order = $orderId > 0 ? wc_get_order($orderId) : false;

        if (!$order instanceof \WC_Order || $orderKey === '' || !hash_equals((string) $order->get_order_key(), $orderKey)) {
            wp_die('', '', ['response' => 403]);
        }

        $throttleKey = 'iyzico_iframe_note_'.$order->get_id();
        if ($order->get_payment_method() === 'iyzico' && $order->has_status(['pending', 'failed']) && !get_transient($throttleKey)) {
            set_transient($throttleKey, 1, MINUTE_IN_SECONDS);
            $order->add_order_note(
                __('iyzico Checkout iframe fully loaded in customer browser (iyziInit detected).', 'iyzico-woocommerce'),
                0,
                true
            );
        }

        wp_die('', '', ['response' => 200]);
    }

    private function getBuyerProtection()
    {
        if ($this->buyerProtection === null) {
            $this->buyerProtection = new BuyerProtection();
        }
        return $this->buyerProtection;
    }
}