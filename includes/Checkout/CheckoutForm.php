<?php

namespace Iyzico\IyzipayWoocommerce\Checkout;

defined('ABSPATH') || exit;

use Exception;
use Iyzico\IyzipayWoocommerce\Admin\SettingsPage;
use Iyzico\IyzipayWoocommerce\Common\Helpers\CookieManager;
use Iyzico\IyzipayWoocommerce\Common\Helpers\DataFactory;
use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;
use Iyzico\IyzipayWoocommerce\Common\Helpers\PaymentProcessor;
use Iyzico\IyzipayWoocommerce\Common\Helpers\PriceHelper;
use Iyzico\IyzipayWoocommerce\Common\Helpers\RefundProcessor;
use Iyzico\IyzipayWoocommerce\Common\Helpers\VersionChecker;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use Iyzipay\Model\CheckoutFormInitialize;
use Iyzipay\Model\ProtectedOverleyScript;
use Iyzipay\Options;
use Iyzipay\Request\CreateCheckoutFormInitializeRequest;
use Iyzipay\Request\RetrieveProtectedOverleyScriptRequest;
use Throwable;
use WC_Payment_Gateway;

class CheckoutForm extends WC_Payment_Gateway
{

    public $checkoutSettings;
    public $order;
    public $form_fields;
    public $supports = [];
    public $has_fields;
    public $cookieManager;
    public $versionChecker;
    public $logger;
    public $priceHelper;
    public $paymentProcessor;
    public $checkoutDataFactory;
    public $checkoutView;
    public $adminSettings;
    public $refundProcessor;
    public $databaseManager;

    public function __construct()
    {
        $this->id = "iyzico";
        $this->method_title = 'iyzico Checkout';
        $this->method_description = 'Best Payment Solution';

        $this->checkoutSettings = new CheckoutSettings();
        $this->form_fields = $this->checkoutSettings->getFormFields();
        $this->init_settings();
        $settings = $this->checkoutSettings->getSettings();

        $this->enabled = $settings['enabled'];
        $this->title = $settings['title'];
        $this->description = $settings['description'];
        $this->order_button_text = $settings['button_text'] ?? '';
        $this->icon = $settings['icon'] ?? '';
        $this->has_fields = true;
        $this->supports = [
            'products',
            'refunds'
        ];

        $this->databaseManager = new DatabaseManager();
        $this->logger = new Logger();
        $this->cookieManager = new CookieManager();
        $this->priceHelper = new PriceHelper();
        $this->paymentProcessor = new PaymentProcessor();
        $this->checkoutDataFactory = new DataFactory();
        $this->checkoutView = new CheckoutView();
        $this->adminSettings = new SettingsPage();
        $this->refundProcessor = new RefundProcessor();

    }

    /**
     * Get translated method title
     * @return string
     */
    public function get_method_title()
    {
        return __('iyzico Checkout', 'iyzico-woocommerce');
    }

    /**
     * Get translated method description
     * @return string
     */
    public function get_method_description()
    {
        return __('Best Payment Solution', 'iyzico-woocommerce');
    }

    public function admin_overlay_script()
    {
        // Nothing to fetch without credentials.
        if (!$this->checkoutSettings->findByKey('api_key') || !$this->checkoutSettings->findByKey('secret_key')) {
            return true;
        }

        $overlayScriptRequest = new RetrieveProtectedOverleyScriptRequest();
        $overlayScriptRequest->setLocale(strtolower((string) $this->checkoutSettings->findByKey('form_language')) ?: 'tr');
        $overlayScriptRequest->setConversationId(wp_rand(100000, 999999));
        $overlayScriptRequest->setPosition($this->checkoutSettings->findByKey('overlay_script'));

        // Runs inside the settings save: a provider outage must not break saving.
        try {
            $overlayScriptResponse = ProtectedOverleyScript::retrieve($overlayScriptRequest, $this->create_options());
        } catch (Throwable $e) {
            $this->logger->error('Overlay script retrieve failed: '.$e->getMessage());
            return true;
        }

        $protectedShopId = $overlayScriptResponse->getProtectedShopId();
        if ($protectedShopId !== null && $protectedShopId !== '') {
            update_option('iyzico_overlay_token', sanitize_text_field((string) $protectedShopId), true);
        } elseif ($overlayScriptResponse->getStatus() !== 'success') {
            $this->logger->warn('Overlay script retrieve returned no shop id: '.(string) $overlayScriptResponse->getErrorMessage());
        }

        return true;
    }

    /**
     * Runs the TLS probe on settings save instead of on the payment path.
     */
    public function process_admin_options()
    {
        $saved = parent::process_admin_options();

        if ($this->versionChecker === null) {
            $this->versionChecker = new VersionChecker();
        }
        $this->versionChecker->check($this->checkoutSettings->findByKey('api_type'));

        return $saved;
    }

    /**
     * Only a known iyzico host can be saved, and only by an administrator.
     */
    public function validate_api_type_field($key, $value)
    {
        $fields = $this->get_form_fields();
        $options = isset($fields[$key]['options']) ? $fields[$key]['options'] : [];
        $value = is_string($value) ? wp_unslash($value) : '';

        if (current_user_can('manage_options') && array_key_exists($value, $options)) {
            return $value;
        }

        $stored = $this->get_option($key);

        return is_string($stored) && array_key_exists($stored, $options) ? $stored : ($fields[$key]['default'] ?? '');
    }

    public function validate_api_key_field($key, $value)
    {
        if (!current_user_can('manage_options')) {
            return $this->get_option($key);
        }

        return $this->validate_text_field($key, $value);
    }

    /**
     * The secret is rendered empty, so a blank submit keeps the stored one.
     */
    public function validate_secret_key_field($key, $value)
    {
        $value = $this->validate_password_field($key, is_string($value) ? $value : '');

        if ($value === '' || !current_user_can('manage_options')) {
            return $this->get_option($key);
        }

        return $value;
    }

    /**
     * Never print the stored secret into the settings page source.
     */
    public function generate_password_html($key, $data)
    {
        if ($key !== 'secret_key') {
            return parent::generate_password_html($key, $data);
        }

        $settings = $this->settings;
        if ((string) $this->get_option($key) !== '') {
            $data['placeholder'] = __('Saved (hidden)', 'iyzico-woocommerce');
        }

        $this->settings[$key] = '';
        $html = parent::generate_password_html($key, $data);
        $this->settings = $settings;

        return $html;
    }

    protected function create_options()
    {
        $options = new Options();
        $options->setApiKey($this->checkoutSettings->findByKey('api_key'));
        $options->setSecretKey($this->checkoutSettings->findByKey('secret_key'));
        $options->setBaseUrl($this->checkoutSettings->getApiBaseUrl());

        return $options;
    }

    public function handle_api_request()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['wc-api']) && $_GET['wc-api'] === 'iyzipay') {
            $this->paymentProcessor->processCallback();
            exit;
        }
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        return $this->refundProcessor->refund($order_id, $amount);
    }

    public function process_payment($order_id)
    {
        try {
            $this->order = wc_get_order($order_id);
            $this->order->add_order_note(__('Order initialized via iyzico Checkout.', 'iyzico-woocommerce'), 0, true);
            $formType = $this->checkoutSettings->findByKey('form_class');

            if ($formType === 'redirect') {
                $this->order->add_order_note(__(
                    "This order will be processed on the iyzico payment page.",
                    "iyzico-woocommerce"
                ));
                $this->order->add_order_note(
                    __('Customer was redirected to iyzico hosted payment page (redirect flow).', 'iyzico-woocommerce'),
                    0,
                    true
                );
                $checkoutFormInitialize = $this->create_payment($order_id);
                if ($checkoutFormInitialize->getStatus() !== 'failure') {
                    // No page URL (unknown result) becomes '' and redirect_to_iyzico() shows a notice.
                    $paymentPageUrl = (string) $checkoutFormInitialize->getPaymentPageUrl();
                    return $this->redirect_to_iyzico($paymentPageUrl);
                }

                $errorMessage = $checkoutFormInitialize->getErrorMessage();
                wc_add_notice(
                    $errorMessage ?: __("An unknown error occurred during the payment process. Please try again.", "iyzico-woocommerce"),
                    'error'
                );

                return ['result' => 'failure'];
            }

            return [
                'result' => 'success',
                'redirect' => $this->order->get_checkout_payment_url(true)
            ];
        } catch (Exception $e) {
            wc_add_notice($e->getMessage(), 'error');

            return ['result' => 'failure'];
        } catch (Throwable $e) {
            // Internal errors are logged, not shown to the customer.
            $this->logger->error('process_payment failed: '.$e->getMessage());
            wc_add_notice(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ), 'error');

            return ['result' => 'failure'];
        }
    }

    protected function create_payment($orderId)
    {
        $this->cookieManager->setWooCommerceSessionCookie();

        // Get WC, Customer, Order, Currency, Checkout Data, Price and PaidPrice
        global $woocommerce;
        $customer = wp_get_current_user();
        $order = wc_get_order($orderId);
        $checkoutData = $this->checkoutDataFactory->prepareCheckoutData($customer, $order);
        // The order's own currency, not the session's (multi-currency plugins can differ).
        $currency = $order->get_currency();
        $price = $this->checkoutDataFactory->createPrice($checkoutData['basketItems']);
        $orderTotal = number_format((float) $order->get_total(), 2, '.', '');
        $paidPrice = $this->priceHelper->priceParser($orderTotal);
        $callbackUrl = add_query_arg('wc-api', 'iyzipay', $order->get_checkout_order_received_url());
        $conversationId = uniqid(strval($orderId));

        // WooCommerce Session Settings
        $woocommerce->session->set('conversationId', $conversationId);
        $woocommerce->session->set('customerId', $customer->ID);
        $woocommerce->session->set('totalAmount', $order->get_total());

        // Payment Source Settings
        $paymentSource = "WOOCOMMERCE|$woocommerce->version|"."CARRERA-".IYZICO_PLUGIN_VERSION;
        $affiliate = $this->checkoutSettings->findByKey('affiliate_network');
        if (strlen($affiliate) > 0) {
            $paymentSource = "$paymentSource|$affiliate";
        }

        // Form Language Settings
        $settingsLang = $this->checkoutSettings->findByKey('form_language');
        if ($settingsLang === null || strlen($settingsLang) === 0 || $settingsLang === false) {
            $language = "tr";
        } else {
            $language = strtolower($settingsLang);
        }

        // Create Request
        $request = new CreateCheckoutFormInitializeRequest();
        $request->setLocale($language);
        $request->setConversationId($conversationId);
        $request->setPrice($price);
        $request->setPaidPrice($paidPrice);
        $request->setCurrency($currency);
        $request->setBasketId($orderId);
        $request->setPaymentGroup("PRODUCT");
        $request->setPaymentSource($paymentSource);
        $request->setCallbackUrl($callbackUrl);
        $request->setForceThreeDS("0");
        $request->setBuyer($checkoutData['buyer']);
        $request->setBillingAddress($checkoutData['billingAddress']);
        isset($checkoutData['shippingAddress']) ? $request->setShippingAddress($checkoutData['shippingAddress']) : null;
        $request->setBasketItems($checkoutData['basketItems']);

        // Create Options
        $options = $this->create_options();

        // Check Request Logs Settings
        $isSave = $this->checkoutSettings->findByKey('request_log_enabled');
        $isSave === 'yes' ? $this->logger->info("CheckoutFormInitialize Request: ".$this->checkoutDataFactory->maskRequestForLog($request->toJsonString())) : null;

        // Payment Initialize Request Response
        $response = CheckoutFormInitialize::create($request, $options);

        // Save iyzico Order Table; total_amount is the reference amount for settlement checks.
        $token = $response->getToken();
        $status = $response->getStatus();
        $saved = $this->databaseManager->createOrUpdateOrder(
            null,
            $orderId,
            $conversationId,
            $token,
            $orderTotal,
            $status,
            null
        );

        if ($status !== 'success') {
            // iyzico's reason is for the merchant (log); the customer gets the generic message.
            $this->logger->error(sprintf(
                'create_payment: iyzico did not start the payment for order %s (conversationId %s, status %s): [%s] %s',
                $orderId,
                $conversationId,
                is_scalar($status) ? (string) $status : 'none',
                (string) $response->getErrorCode(),
                preg_replace('/[\r\n]+/', ' ', (string) ($response->getErrorMessage() ?: 'no response'))
            ));
            $response->setErrorMessage(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ));
        }

        // Callback and webhooks match a payment only through this row; without it the form is withheld.
        if (!$saved && $status !== 'failure' && is_scalar($token) && (string) $token !== '') {
            $this->logger->error('create_payment: iyzico order row could not be saved for order '.$orderId.', payment form withheld');
            $response->setStatus('failure');
            $response->setErrorMessage(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ));
            $response->setCheckoutFormContent(null);
            $response->setPaymentPageUrl(null);
        }

        return $response;
    }

    public function redirect_to_iyzico(string $paymentPageUrl)
    {
        if (strlen($paymentPageUrl) === 0) {
            wc_add_notice(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ), 'error');
            return [
                'result' => 'failure'
            ];
        }

        return [
            'result' => 'success',
            'redirect' => $paymentPageUrl
        ];
    }

    public function checkout_form($orderId)
    {
        $checkoutFormInitialize = $this->create_payment($orderId);
        $order = wc_get_order($orderId);
        if ($order) {
            $this->checkoutView->setOrder((int) $order->get_id(), (string) $order->get_order_key());
        }
        $this->checkoutView->renderCheckoutForm($checkoutFormInitialize);
    }

    public function display_errors()
    {
        global $woocommerce;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['payment']) && $_GET['payment'] === 'failed') {
            // Only the session's message is shown; ?msg= is attacker-controllable and ignored.
            $error = $woocommerce->session ? $woocommerce->session->get('iyzico_error') : null;

            if (!is_string($error) || $error === '') {
                $error = __('Payment failed.', 'iyzico-woocommerce');
            }

            wc_add_notice(esc_html($error), 'error');
            if (WC()->session) {
                WC()->session->__unset('iyzico_error');
            }
        }
    }

    public function admin_options()
    {
        // WooCommerce's own escaped settings markup, printed as core gateways do.
        parent::admin_options();
        $this->adminSettings->getHtmlContent();
    }

    public function load_form()
    {
        wp_enqueue_style(
            'iyzico-loading-style',
            plugin_dir_url(IYZICO_PLUGIN_BASEFILE).'assets/css/iyzico-loading.css',
            array(),
            IYZICO_PLUGIN_VERSION
        );
        $this->checkoutView->renderLoadingHtml();
    }
}
