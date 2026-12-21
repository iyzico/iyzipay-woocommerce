<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

class TlsVerifier
{
    private const KNOWN_HOSTS = ['https://api.iyzipay.com', 'https://sandbox-api.iyzipay.com'];
    private const FAILURE_TRANSIENT = 'iyzico_tls_check_failed';

    private $tlsUrl = 'https://api.iyzipay.com';

    public function __construct($apiBaseUrl = null)
    {
        // Probe the configured environment, but only ever a known iyzico host.
        if (is_string($apiBaseUrl) && in_array($apiBaseUrl, self::KNOWN_HOSTS, true)) {
            $this->tlsUrl = $apiBaseUrl;
        }
    }

    public function verifyAndGetVersion()
    {
        $tlsVersion = get_option('iyziTLS');

        // A recent failure is cached so the blocking probe does not repeat on every save.
        if ($tlsVersion != 1.2 && !get_transient(self::FAILURE_TRANSIENT)) {
            $result = $this->verifyTLS($this->tlsUrl);
            if ($result) {
                $tlsVersion = 1.2;
                $this->updateTlsVersionOption($tlsVersion);
            } else {
                set_transient(self::FAILURE_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS);
            }
        }

        return $tlsVersion;
    }

    private function verifyTLS($url)
    {
        $response = wp_remote_get($url, [
            'timeout' => 10,
            'sslverify' => true
        ]);

        // Any completed HTTPS response proves the handshake; the body is irrelevant.
        return !is_wp_error($response);
    }

    private function updateTlsVersionOption($version)
    {
        // Read only on settings save, so it does not need to be autoloaded.
        update_option('iyziTLS', $version, false);
    }
}
