<?php

namespace Iyzico\IyzipayWoocommerce\Checkout;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Common\Abstracts\Config;
use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;
use Iyzico\IyzipayWoocommerce\Common\Helpers\WebhookHelper;

class CheckoutSettings extends Config
{
    // H5: the only hosts that receive the credentials and whose answers can settle an order.
    public const LIVE_API_HOST = 'https://api.iyzipay.com';
    public const SANDBOX_API_HOST = 'https://sandbox-api.iyzipay.com';
    public const API_HOSTS = [self::LIVE_API_HOST, self::SANDBOX_API_HOST];

    public $optionsTableKey = 'woocommerce_iyzico_settings';
    public $form_fields = [];

    public function __construct()
    {
        $webhookUrl = WebhookHelper::url();
        $webhookDescription = esc_html($webhookUrl);
        $isAdministrator = is_admin() && current_user_can('manage_options');

        if ($isAdministrator) {
            $regenerateUrl = wp_nonce_url(
                admin_url('admin-post.php?action=iyzico_regenerate_webhook_key'),
                'iyzico_regenerate_webhook_key'
            );
            $registerUrl = wp_nonce_url(
                admin_url('admin-post.php?action=iyzico_register_webhook_url'),
                'iyzico_register_webhook_url'
            );
            $webhookDescription .= '<br><a href="'.esc_url($registerUrl).'">'
                .esc_html__('Update webhook URL in iyzico', 'iyzico-woocommerce').'</a>'
                .' | <a href="'.esc_url($regenerateUrl).'">'
                .esc_html__('Regenerate webhook key', 'iyzico-woocommerce').'</a><br>'
                .esc_html__('Regenerating replaces the key and sends the new webhook URL to iyzico. If that fails, update the webhook URL in your iyzico merchant panel yourself, otherwise iyzico notifications will not reach your store.', 'iyzico-woocommerce');
        }

        $this->form_fields = [
            'webhook_url' => [
                'title' => __('Webhook URL', 'iyzico-woocommerce'),
                'type' => 'title',
                'description' => $webhookDescription,
            ],
            'api_type' => [
                'title' => __('Environment', 'iyzico-woocommerce'),
                'type' => 'select',
                'required' => true,
                'default' => 'https://sandbox-api.iyzipay.com',
                'options' => [
                    'https://api.iyzipay.com' => __('Live', 'iyzico-woocommerce'),
                    'https://sandbox-api.iyzipay.com' => __('Sandbox / Test', 'iyzico-woocommerce')
                ],
            ],
            'api_key' => [
                'title' => __('API Key', 'iyzico-woocommerce'),
                'type' => 'text',
                'custom_attributes' => ['autocomplete' => 'off']
            ],
            'secret_key' => [
                'title' => __('Secret Key', 'iyzico-woocommerce'),
                'type' => 'password',
                'description' => __('Leave blank to keep the saved secret key.', 'iyzico-woocommerce'),
                // Stops browsers autofilling a login password, which would replace the secret on save.
                'custom_attributes' => ['autocomplete' => 'new-password']
            ],
            'title' => [
                'title' => __('Payment Value', 'iyzico-woocommerce'),
                'type' => 'text',
                'description' => __('This message will show to the user during checkout.', 'iyzico-woocommerce'),
                'default' => __('Pay with Bank/Debit Card', 'iyzico-woocommerce')
            ],
            'description' => [
                'title' => __('Payment Form Description Value', 'iyzico-woocommerce'),
                'type' => 'text',
                'description' => __('This controls the description which the user sees during checkout.',
                    'iyzico-woocommerce'),
                'default' => __('Pay with your credit card or debit card via iyzico.', 'iyzico-woocommerce')
            ],
            'form_class' => [
                'title' => __('Payment Form Design', 'iyzico-woocommerce'),
                'type' => 'select',
                'default' => 'popup',
                'options' => [
                    'responsive' => __('Responsive', 'iyzico-woocommerce'),
                    'popup' => __('Popup', 'iyzico-woocommerce'),
                    'redirect' => __('Redirect', 'iyzico-woocommerce')
                ]
            ],
            'payment_checkout_value' => [
                'title' => __('Payment Checkout Value', 'iyzico-woocommerce'),
                'type' => 'text',
                'description' => __('This controls the description which the user sees during checkout.',
                    'iyzico-woocommerce'),
                'default' => __(
                    'Thank you for your order, please enter your card information in the payment form below to pay with iyzico checkout.',
                    'iyzico-woocommerce'
                ),
                'desc_tip' => true,
            ],
            'order_status' => [
                'title' => __('Order Status', 'iyzico-woocommerce'),
                'type' => 'select',
                'description' => __('Recommended, Default', 'iyzico-woocommerce'),
                'default' => 'default',
                // Only statuses that make sense for a paid order are offered.
                'options' => [
                    'default' => __('Default', 'iyzico-woocommerce'),
                    'processing' => __('Processing', 'iyzico-woocommerce'),
                    'on-hold' => __('On-Hold', 'iyzico-woocommerce'),
                    'completed' => __('Completed', 'iyzico-woocommerce'),
                ]
            ],
            'overlay_script' => [
                'title' => __('Buyer Protection - Logo', 'iyzico-woocommerce'),
                'type' => 'select',
                'required' => false,
                'default' => 'hide',
                'options' => [
                    'bottomLeft' => __('Bottom Left + Product Detail', 'iyzico-woocommerce'),
                    'bottomRight' => __('Bottom Right + Product Detail', 'iyzico-woocommerce'),
                    'onlyOverlayScript' => __('Only Overlay Script', 'iyzico-woocommerce'),
                    'onlyProductDetailScript' => __('Only Product Detail Script', 'iyzico-woocommerce'),
                    'hide' => __('Hide', 'iyzico-woocommerce')
                ]
            ],
            'form_language' => [
                'title' => __('Payment Form Language', 'iyzico-woocommerce'),
                'type' => 'select',
                'required' => true,
                'default' => 'TR',
                'options' => [
                    'TR' => __('Turkish', 'iyzico-woocommerce'),
                    'EN' => __('English', 'iyzico-woocommerce')
                ]
            ],
            'affiliate_network' => [
                'title' => __('Affiliate Network', 'iyzico-woocommerce'),
                'type' => 'text',
                'required' => false,
                'description' => __('Payment source for agency', 'iyzico-woocommerce'),
                'default' => '',
                'custom_attributes' => ['maxlength' => 14]
            ],
            'enabled' => [
                'title' => __('Enable/Disable', 'iyzico-woocommerce'),
                'label' => __('Enable iyzico Checkout Form', 'iyzico-woocommerce'),
                'type' => 'checkbox',
                'default' => 'no'
            ],
            'request_log_enabled' => [
                'title' => __('Request Log', 'iyzico-woocommerce'),
                'label' => __('Enable request log', 'iyzico-woocommerce'),
                'description' => __('Logs are stored in a protected folder under wp-content/uploads.', 'iyzico-woocommerce'),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'google_products_feed' => [
                'title' => __('Product Feed', 'iyzico-woocommerce'),
                'label' => __('Share my product feed with iyzico', 'iyzico-woocommerce'),
                'type' => 'checkbox',
                'default' => 'no',
                'description' => self::productFeedDescription(),
            ],
        ];

        // Credentials and host are saved only for administrators (enforced in CheckoutForm validators).
        if (is_admin() && !$isAdministrator) {
            foreach (['api_type', 'api_key', 'secret_key'] as $key) {
                $this->form_fields[$key]['disabled'] = true;
                $this->form_fields[$key]['description'] = __('Only administrators can change this setting.', 'iyzico-woocommerce');
            }
        }

        $this->defaultSettings = [];
        foreach ($this->form_fields as $key => $field) {
            if ($field['type'] === 'title') {
                continue;
            }
            $this->defaultSettings[$key] = $field['default'] ?? '';
        }
    }

    public function getFormFields()
    {
        return $this->form_fields;
    }

    public static function isApiHost($host): bool
    {
        return is_string($host) && in_array($host, self::API_HOSTS, true);
    }

    /**
     * H5: every iyzico API call uses this host. A stored host that is not iyzico's (saved before
     * the setting was validated) is never used: requests go to the sandbox instead, where live
     * credentials fail, until an administrator saves the iyzico settings.
     */
    /**
     * The plugin does not send the feed anywhere by default: the merchant enters its URL in the
     * iyzico merchant panel, so the URL is shown here once the feed has been generated.
     */
    private static function productFeedDescription(): string
    {
        $description = __(
            'When enabled, a daily product XML feed (product names, descriptions, prices, stock and images) is published under wp-content/uploads/iyzico-google-products/. Enter its URL in the iyzico merchant panel under Settings > Company Settings > Upload Your Products with XML. Disabling it stops the schedule and deletes the published feed.',
            'iyzico-woocommerce'
        );

        $xmlUrl = (string) get_option('iyzico_google_products_xml_url', '');
        if ($xmlUrl !== '') {
            /* translators: %s: product feed URL */
            $description .= ' '.sprintf(__('Feed URL: %s', 'iyzico-woocommerce'), esc_url($xmlUrl));
        }

        return $description;
    }

    public function getApiBaseUrl(): string
    {
        $apiType = $this->findByKey('api_type');

        if (self::isApiHost($apiType)) {
            return $apiType;
        }

        (new Logger())->error('iyzico: the stored iyzico environment is not an iyzico API host; the sandbox is used until an administrator saves the iyzico settings.');

        return self::SANDBOX_API_HOST;
    }
}