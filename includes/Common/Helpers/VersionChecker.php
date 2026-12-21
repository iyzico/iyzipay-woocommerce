<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

class VersionChecker
{

    public $logger;

    public function __construct()
    {
        $this->logger = new Logger();
    }

    /**
     * @param string|null $apiBaseUrl Configured iyzico host to probe; defaults to live.
     */
    public function check($apiBaseUrl = null)
    {
        $this->checkPhpVersion();
        $this->checkTlsVersion($apiBaseUrl);
    }

    private function checkPhpVersion()
    {
        if (version_compare(PHP_VERSION, '8.2', '<')) {
            $this->logger->error('Required PHP 8.2 and greater for iyzico WooCommerce Payment Gateway');
        }
    }

    private function checkTlsVersion($apiBaseUrl = null)
    {
        $tlsVerifier = new TlsVerifier($apiBaseUrl);
        $currentTlsVersion = $tlsVerifier->verifyAndGetVersion();
        $requiredTlsVersion = 1.2;

        if ($currentTlsVersion < $requiredTlsVersion) {
            $this->logger->error('Required TLS 1.2 and greater for iyzico WooCommerce Payment Gateway');
        }
    }
}
