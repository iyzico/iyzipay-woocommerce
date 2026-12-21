<?php

namespace Iyzico\IyzipayWoocommerce\Pwi;

defined('ABSPATH') || exit;

use Exception;
use Iyzico\IyzipayWoocommerce\Admin\SettingsPage;
use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;
use Iyzico\IyzipayWoocommerce\Common\Helpers\CookieManager;
use Iyzico\IyzipayWoocommerce\Common\Helpers\DataFactory;
use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;
use Iyzico\IyzipayWoocommerce\Common\Helpers\PriceHelper;
use Iyzico\IyzipayWoocommerce\Common\Helpers\RefundProcessor;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use Iyzipay\Model\PayWithIyzicoInitialize;
use Iyzipay\Options;
use Iyzipay\Request\CreatePayWithIyzicoInitializeRequest;
use Throwable;
use WC_Payment_Gateway;

class Pwi extends WC_Payment_Gateway
{

    public $pwiSettings;
    public $order;
    public $form_fields;
    public $logger;
    public $cookieManager;
    public $priceHelper;
    public $checkoutSettings;
    public $pwiDataFactory;
    public $refundProcessor;
    public $adminSettings;
    public $databaseManager;


    public function __construct()
    {
        $this->id = "pwi";
        $this->method_title = 'Pay with iyzico';
        $this->method_description = 'Best Payment Solution';
        $this->pwiSettings = new PwiSettings();
        $this->form_fields = $this->pwiSettings->getFormFields();
        $this->init_settings();
        $settings = $this->pwiSettings->getSettings();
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
        $this->checkoutSettings = new CheckoutSettings();
        $this->adminSettings = new SettingsPage();

        $this->pwiDataFactory = new DataFactory();
        $this->refundProcessor = new RefundProcessor();
    }

    /**
     * Get translated method title
     * @return string
     */
    public function get_method_title()
    {
        return __('Pay with iyzico', 'iyzico-woocommerce');
    }

    /**
     * Get translated method description
     * @return string
     */
    public function get_method_description()
    {
        return __('Best Payment Solution', 'iyzico-woocommerce');
    }

    public function process_payment($order_id)
    {
        try {
            $this->order = wc_get_order($order_id);

            if ($this->order->get_payment_method() !== $this->id) {
                $this->order->set_payment_method($this);
                $this->order->save();
            }

            $this->order->add_order_note(__(
                "This order will be processed on the iyzico payment page.",
                "iyzico-woocommerce"
            ));

            $pwiInitialize = $this->create_payment($order_id);
            if ($pwiInitialize->getStatus() !== 'failure') {
                $paymentPageUrl = (string) $pwiInitialize->getPayWithIyzicoPageUrl();
                return $this->redirect_to_iyzico($paymentPageUrl);
            }

            $errorMessage = $pwiInitialize->getErrorMessage();
            wc_add_notice(
                $errorMessage ?: __("An unknown error occurred during the payment process. Please try again.", "iyzico-woocommerce"),
                'error'
            );
        } catch (Exception $e) {
            wc_add_notice($e->getMessage(), 'error');
        } catch (Throwable $e) {
            // Internal errors are logged, not shown to the customer.
            $this->logger->error('process_payment failed: '.$e->getMessage());
            wc_add_notice(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ), 'error');
        }

        return ['result' => 'failure'];
    }

    protected function create_payment($orderId)
    {
        $this->cookieManager->setWooCommerceSessionCookie();

        // Get WC, Customer, Order, Currency, Checkout Data, Price and PaidPrice
        global $woocommerce;
        $customer = wp_get_current_user();
        $order = wc_get_order($orderId);
        $checkoutData = $this->pwiDataFactory->prepareCheckoutData($customer, $order);
        // The order's own currency, not the session's (multi-currency plugins can differ).
        $currency = $order->get_currency();
        $price = $this->pwiDataFactory->createPrice($checkoutData['basketItems']);
        $orderTotal = number_format((float) $order->get_total(), 2, '.', '');
        $paidPrice = $this->priceHelper->priceParser($orderTotal);
        $callbackUrl = add_query_arg('wc-api', 'iyzipay', $order->get_checkout_order_received_url());
        $conversationId = uniqid(strval($orderId));

        // WooCommerce Session Settings
        $woocommerce->session->set('conversationId', $conversationId);
        $woocommerce->session->set('customerId', $customer->ID);
        $woocommerce->session->set('totalAmount', $order->get_total());

        // Payment Source Settings
        $paymentSource = "WOOCOMMERCE|$woocommerce->version|"."CARRERA-".IYZICO_PLUGIN_VERSION."|PWI";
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
        $request = new CreatePayWithIyzicoInitializeRequest();
        $request->setLocale($language);
        $request->setConversationId($conversationId);
        $request->setPrice($price);
        $request->setPaidPrice($paidPrice);
        $request->setCurrency($currency);
        $request->setBasketId($orderId);
        $request->setPaymentGroup("PRODUCT");
        $request->setPaymentSource($paymentSource);
        $request->setCallbackUrl($callbackUrl);

        // Prepare Checkout Data
        $request->setBuyer($checkoutData['buyer']);
        $request->setBillingAddress($checkoutData['billingAddress']);
        isset($checkoutData['shippingAddress']) ? $request->setShippingAddress($checkoutData['shippingAddress']) : null;
        $request->setBasketItems($checkoutData['basketItems']);

        // Create Options
        $options = $this->create_options();

        // Check Request Logs Settings
        $isSave = $this->checkoutSettings->findByKey('request_log_enabled');
        $isSave === 'yes' ? $this->logger->info("CheckoutFormInitialize Request: ".$this->pwiDataFactory->maskRequestForLog($request->toJsonString())) : null;

        // Payment Initialize Request Response
        $response = PayWithIyzicoInitialize::create($request, $options);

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
                'create_payment: iyzico did not start the Pay with iyzico payment for order %s (conversationId %s, status %s): [%s] %s',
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

        // Callback and webhooks match a payment only through this row; without it the page is withheld.
        if (!$saved && $status !== 'failure' && is_scalar($token) && (string) $token !== '') {
            $this->logger->error('create_payment: iyzico order row could not be saved for order '.$orderId.', payment page withheld');
            $response->setStatus('failure');
            $response->setErrorMessage(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ));
            $response->setPayWithIyzicoContent(null);
            $response->setPaymentPageUrl(null);
        }

        return $response;
    }

    protected function create_options(): Options
    {
        $options = new Options();
        $options->setApiKey($this->checkoutSettings->findByKey('api_key'));
        $options->setSecretKey($this->checkoutSettings->findByKey('secret_key'));
        $options->setBaseUrl($this->checkoutSettings->getApiBaseUrl());

        return $options;
    }

    public function redirect_to_iyzico(string $paymentPageUrl)
    {
        if (strlen($paymentPageUrl) === 0) {
            wc_add_notice(__(
                "An unknown error occurred during the payment process. Please try again.",
                "iyzico-woocommerce"
            ), 'error');

            return ['result' => 'failure'];
        }

        return [
            'result' => 'success',
            'redirect' => $paymentPageUrl
        ];
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        return $this->refundProcessor->refund($order_id, $amount);
    }

    public function admin_options()
    {
        // WooCommerce's own escaped settings markup, printed as core gateways do.
        parent::admin_options();
        $this->adminSettings->getHtmlContent();
    }
}
