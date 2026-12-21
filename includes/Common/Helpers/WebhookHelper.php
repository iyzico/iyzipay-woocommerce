<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use WP_Error;

class WebhookHelper
{
    public const KEY_OPTION = 'iyzicoWebhookUrlKey';
    // 3.5.x generated 6-character keys; AdminHooks asks the merchant to replace anything shorter.
    public const KEY_LENGTH = 32;
    // Real values (UUID tokens, numeric payment IDs, event and status names) are far shorter.
    private const LOG_FIELD_MAX = 64;
    // Requests rejected before their token matches an order log one line per kind per interval.
    private const UNMATCHED_LOG_INTERVAL = 300;

    private $checkoutSettings = null;
    private $paymentProcessor = null;
    private $logger;

    /**
     * Built on every REST request (rest_api_init), so the payment stack is only created
     * once a webhook actually arrives.
     */
    public function __construct()
    {
        $this->logger = new Logger();
    }

    /**
     * New keys only: keys already registered in the iyzico merchant panel are never rotated
     * automatically (see the regenerate action in AdminHooks).
     */
    public static function generateKey(): string
    {
        return wp_generate_password(self::KEY_LENGTH, false);
    }

    /**
     * The webhook URL iyzico is to call. rest_url() follows home_url, the REST prefix and the
     * permalink mode (?rest_route= on plain permalinks); with pretty permalinks it needs $wp_rewrite,
     * which only exists after plugins_loaded. Filterable for sites reached through a proxy or tunnel.
     */
    public static function url(): string
    {
        $route = 'iyzico/v1/webhook/'.self::getKey();
        $url = isset($GLOBALS['wp_rewrite']) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite
            ? rest_url($route)
            : home_url('/'.rest_get_url_prefix().'/'.$route);

        return (string) apply_filters('iyzico_webhook_url', $url, $route);
    }

    /**
     * Registers the webhook URL as the merchant's notification URL at iyzico through the SDK
     * (Webhook::update, POST /payment/notification/update), with the API keys and environment
     * from the settings.
     *
     * @return array{ok: bool, error: string}
     */
    public static function registerWithIyzico(): array
    {
        $settings = new CheckoutSettings();
        $apiKey = (string) $settings->findByKey('api_key');
        $secretKey = (string) $settings->findByKey('secret_key');

        if ($apiKey === '' || $secretKey === '') {
            return ['ok' => false, 'error' => 'missing_api_keys'];
        }

        $options = new \Iyzipay\Options();
        $options->setApiKey($apiKey);
        $options->setSecretKey($secretKey);
        $options->setBaseUrl($settings->getApiBaseUrl());

        $request = new \Iyzipay\Request\UpdateWebhookRequest();
        $request->setLocale(\Iyzipay\Model\Locale::TR);
        $request->setConversationId((string) time());
        $request->setWebhookUrl(self::url());

        try {
            $response = \Iyzipay\Model\Webhook::update($request, $options);
            $ok = strtolower((string) $response->getStatus()) === 'success';
            $error = $ok ? '' : trim((string) $response->getErrorCode().' '.(string) $response->getErrorMessage());
            if (!$ok && $error === '') {
                $error = 'no response'.(IyzicoHttpClient::lastError() !== null ? ': '.IyzicoHttpClient::lastError() : '');
            }
        } catch (\Throwable $e) {
            $ok = false;
            $error = $e->getMessage();
        }

        (new Logger())->info($ok
            ? 'Webhook URL registered with iyzico by user #'.get_current_user_id().'.'
            : 'Webhook URL could not be registered with iyzico: '.$error);

        return ['ok' => $ok, 'error' => $error];
    }

    /**
     * Returns the stored webhook key, creating it on first use. Autoloaded: it is read on every request.
     */
    public static function getKey(): string
    {
        $key = (string) get_option(self::KEY_OPTION, '');

        if ($key === '') {
            $key = self::generateKey();
            update_option(self::KEY_OPTION, $key, true);
        }

        return $key;
    }

    public function addRoute(): void
    {
        $webhookID = self::getKey();

        register_rest_route('iyzico/v1', "/webhook/{$webhookID}", [
            'methods' => 'POST',
            'callback' => [$this, 'processWebhook'],
            'permission_callback' => '__return_true',
            // The key in the path is the only thing guarding this route; keep it out of the /wp-json index.
            'show_in_index' => false,
        ]);
    }

    private function handleSuccessfulPayment($data, $isValidateSignature = false)
    {
        // One compact line per request.
        if ($isValidateSignature) {
            $this->logger->webhook("USE X-IYZ-SIGNATURE-V3: ".wp_json_encode($this->capForLog($data), JSON_UNESCAPED_UNICODE));
            return $this->getPaymentProcessor()->processWebhookWithSignature($data);
        }

        // Anyone who knows the URL key can send unsigned requests (3.5.x keys are short and were
        // listed in /wp-json): a token this store never issued is answered without a line each.
        if (!is_array(DatabaseManager::findOrderByToken($data['token']))) {
            $this->logUnmatched('unknown_token', "NOT USE X-IYZ-SIGNATURE-V3, order not found for token: ".wp_json_encode($this->capForLog($data), JSON_UNESCAPED_UNICODE));

            return new WP_Error('order_not_found', 'Order not found for token.', array('status' => 404));
        }

        $this->logger->webhook("NOT USE X-IYZ-SIGNATURE-V3: ".wp_json_encode($this->capForLog($data), JSON_UNESCAPED_UNICODE));

        return $this->getPaymentProcessor()->processWebhook($data);
    }

    /**
     * Logs at most once per UNMATCHED_LOG_INTERVAL for $kind: requests rejected before their
     * token matches an order can come from anyone who knows the URL key, and must not be able
     * to rotate the real webhook history out of the size-capped log.
     */
    private function logUnmatched(string $kind, string $message): void
    {
        $transientKey = 'iyzico_warn_webhook_'.$kind;

        if (get_transient($transientKey) !== false) {
            return;
        }

        set_transient($transientKey, time(), self::UNMATCHED_LOG_INTERVAL);
        $this->logger->webhook($message.' (repeats not logged for '.self::UNMATCHED_LOG_INTERVAL.' s)');
    }

    /**
     * Fields are caller-sized and logged before the payment is verified; cap them so a crafted
     * payload cannot push real entries out of the size-rotated log.
     */
    private function capForLog(array $data): array
    {
        return array_map(function ($value) {
            $value = (string) $value;

            return mb_strlen($value) > self::LOG_FIELD_MAX ? mb_substr($value, 0, self::LOG_FIELD_MAX).'...' : $value;
        }, $data);
    }

    private function getPaymentProcessor(): PaymentProcessor
    {
        if ($this->paymentProcessor === null) {
            $this->paymentProcessor = new PaymentProcessor();
        }

        return $this->paymentProcessor;
    }

    private function getCheckoutSettings(): CheckoutSettings
    {
        if ($this->checkoutSettings === null) {
            $this->checkoutSettings = new CheckoutSettings();
        }

        return $this->checkoutSettings;
    }

    /**
     * @return \WP_REST_Response|WP_Error
     */
    public function processWebhook($request)
    {
        // WP_REST_Request normalises header names (case-insensitive, "-" => "_").
        $iyzicoSignature = $request->get_header('x_iyz_signature_v3');

        if ($iyzicoSignature !== null) {
            return $this->processWebhookV3($request, $iyzicoSignature);
        }

        return $this->processWebhookDefault($request);
    }

    public function processWebhookV3($request, $iyzicoSignature)
    {
        $params = wp_parse_args($request->get_json_params());
        $secretKey = (string) $this->getCheckoutSettings()->findByKey('secret_key');

        if (!is_string($iyzicoSignature) || !preg_match('/^[a-f0-9]{64}$/i', $iyzicoSignature) || $secretKey === '') {
            $this->logUnmatched('malformed_signature', 'X-IYZ-SIGNATURE-V3 malformed signature header.');

            return new WP_Error('signature_not_valid', 'Error, invalid signature value.', array('status' => 401));
        }

        // Some events (e.g. bank transfer) arrive without iyziPaymentId or paymentConversationId;
        // they are signed as empty strings and the settle path reads the payment from iyzico anyway.
        $requiredParams = ['iyziEventType', 'token', 'status'];
        foreach ($requiredParams as $param) {
            if (empty($params[$param])) {
                $this->logUnmatched('missing_param', "Error, missing param: $param");

                return new WP_Error('missing_param', "Error, missing param: $param", array('status' => 400));
            }
        }

        $iyziEventType = sanitize_text_field($params['iyziEventType']);
        $iyziPaymentId = sanitize_text_field($params['iyziPaymentId'] ?? '');
        $token = sanitize_text_field($params['token']);
        $paymentConversationId = sanitize_text_field($params['paymentConversationId'] ?? '');
        $status = sanitize_text_field($params['status']);
        $key = $secretKey.$iyziEventType.$iyziPaymentId.$token.$paymentConversationId.$status;
        $hmac256Signature = bin2hex(hash_hmac('sha256', $key, $secretKey, true));

        if (hash_equals($hmac256Signature, strtolower($iyzicoSignature))) {
            $data = [
                'token' => $token,
                'iyziPaymentId' => $iyziPaymentId,
                'iyziEventType' => $iyziEventType,
                'paymentConversationId' => $paymentConversationId,
                'status' => $status,
            ];

            return $this->handleSuccessfulPayment($data, true);
        } else {
            $this->logUnmatched('invalid_signature', 'X-IYZ-SIGNATURE-V3 invalid signature.');

            return new WP_Error('signature_not_valid', 'Error, invalid signature value.', array('status' => 401));
        }
    }

    public function processWebhookDefault($request)
    {
        $params = wp_parse_args($request->get_json_params());
        $requiredParams = ['iyziEventType', 'token'];
        foreach ($requiredParams as $param) {
            if (empty($params[$param])) {
                $this->logUnmatched('missing_param', "Error, missing param: $param");

                return new WP_Error('missing_param', "Error, missing param: $param", array('status' => 400));
            }
        }

        $data = [
            'iyziEventType' => sanitize_text_field($params['iyziEventType']),
            'token' => sanitize_text_field($params['token']),
            'paymentConversationId' => sanitize_text_field($params['paymentConversationId'] ?? ''),
        ];

        return $this->handleSuccessfulPayment($data);
    }
}