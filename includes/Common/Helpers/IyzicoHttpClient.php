<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzipay\ApiResource;
use Iyzipay\HttpClient;

/**
 * Same requests as the SDK's DefaultHttpClient, but with connect/total timeouts: the SDK sets none,
 * so a stalled connection to iyzico could hold a PHP worker for minutes.
 *
 * On a transport failure it returns curl_exec()'s false unchanged, so the SDK maps an all-null
 * response exactly as before; callers must treat a null status as "result unknown".
 */
class IyzicoHttpClient implements HttpClient
{
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 20;

    private static $registered = false;
    private static $lastError = null;

    public static function register(): void
    {
        if (self::$registered || !class_exists(ApiResource::class)) {
            return;
        }

        ApiResource::setHttpClient(new self());
        self::$registered = true;
    }

    /**
     * Error of the most recent request, or null if it reached iyzico. For logging only.
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    public function get($url)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "GET",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
        ]);
    }

    public function getV2($url, $header)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "GET",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $header,
        ]);
    }

    public function post($url, $header, $content)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $header,
        ]);
    }

    public function put($url, $header, $content)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "PUT",
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $header,
        ]);
    }

    /**
     * Not part of the interface, but the SDK calls it (IyziLinkUpdateProductStatus).
     */
    public function patch($url, $header, $content)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "PATCH",
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $header,
        ]);
    }

    public function delete($url, $header, $content = null)
    {
        return $this->exec($url, [
            CURLOPT_CUSTOMREQUEST => "DELETE",
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_VERBOSE => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $header,
        ]);
    }

    private function exec($url, array $options)
    {
        self::$lastError = null;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
        $ch = curl_init($url);
        if ($ch === false) {
            $this->fail($url, 'cURL could not be initialised');

            return false;
        }

        $options[CURLOPT_CONNECTTIMEOUT] = self::CONNECT_TIMEOUT;
        $options[CURLOPT_TIMEOUT] = self::TIMEOUT;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
        curl_setopt_array($ch, $options);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
        $result = curl_exec($ch);

        if ($result === false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno,WordPress.WP.AlternativeFunctions.curl_curl_error
            $this->fail($url, sprintf('cURL error %d: %s', curl_errno($ch), curl_error($ch)));
        } else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode >= 500) {
                // The body is still handed to the SDK; this only explains a likely unmapped response.
                $this->fail($url, sprintf('HTTP %d response', $httpCode));
            }
        }

        // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5.
        if (PHP_VERSION_ID < 80000) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
            curl_close($ch);
        }

        return $result;
    }

    private function fail($url, string $error): void
    {
        self::$lastError = $error;

        // Path only: the query string is not needed to diagnose a transport error.
        (new Logger())->error('iyzico API request to '.strtok((string) $url, '?').' failed: '.$error);
    }
}
