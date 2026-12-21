<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;

/**
 * Signed JSON requests to iyzico endpoints the bundled SDK does not cover. Uses the merchant's
 * API keys and the environment selected in the settings (only the two iyzico hosts are accepted
 * there), and the same IYZWSv2 signature as the iyzipay SDK.
 */
class IyzicoApi
{
    private const TIMEOUT = 20;

    /**
     * @param array<string, mixed> $body
     *
     * @return array{ok: bool, code: int, data: array<string, mixed>|null, error: string}
     */
    public static function post(string $path, array $body): array
    {
        $settings = new CheckoutSettings();
        $apiKey = (string) $settings->findByKey('api_key');
        $secretKey = (string) $settings->findByKey('secret_key');

        if ($apiKey === '' || $secretKey === '') {
            return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'missing_api_keys'];
        }

        $json = (string) wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = wp_remote_post($settings->getApiBaseUrl().$path, [
            'timeout' => self::TIMEOUT,
            'headers' => array_merge(
                ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                self::authorizationHeaders($path, $json, $apiKey, $secretKey)
            ),
            'body' => $json,
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'error' => $response->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        $data = is_array($data) ? $data : null;
        $status = $data !== null ? strtolower((string) ($data['status'] ?? '')) : '';
        $ok = $code >= 200 && $code < 300 && $status !== 'failure';

        $error = '';
        if (!$ok) {
            $error = $data !== null
                ? trim((string) ($data['errorCode'] ?? '').' '.(string) ($data['errorMessage'] ?? $data['message'] ?? ''))
                : '';
            $error = $error !== '' ? $error : 'HTTP '.$code;
        }

        return ['ok' => $ok, 'code' => $code, 'data' => $data, 'error' => $error];
    }

    /**
     * IYZWSv2 header, as the iyzipay SDK builds it: HMAC-SHA256 over random key + path + JSON body.
     *
     * @return array<string, string>
     */
    public static function authorizationHeaders(string $path, string $body, string $apiKey, string $secretKey): array
    {
        $randomKey = wp_generate_password(16, false);
        $signature = bin2hex(hash_hmac('sha256', $randomKey.$path.$body, $secretKey, true));

        return [
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- iyzico's auth format
            'Authorization' => 'IYZWSv2 '.base64_encode('apiKey:'.$apiKey.'&randomKey:'.$randomKey.'&signature:'.$signature),
            'x-iyzi-rnd' => $randomKey,
        ];
    }
}
