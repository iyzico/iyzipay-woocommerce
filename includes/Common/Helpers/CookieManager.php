<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

class CookieManager
{
    public function setWooCommerceSessionCookie()
    {
        $wooCommerceCookieKey = $this->findWooCommerceCookieKey();

        // SameSite=None requires Secure; on plain HTTP leave WooCommerce's cookie untouched.
        if (!is_ssl() || headers_sent()) {
            return;
        }

        if ($wooCommerceCookieKey && isset($_COOKIE[$wooCommerceCookieKey])) {
            $cookieValue = sanitize_text_field(wp_unslash($_COOKIE[$wooCommerceCookieKey]));

            // Re-issue the cookie with the same scope/lifetime WooCommerce uses, only adding SameSite=None
            // so the session survives the cross-site POST back from the iyzico payment page.
            // WooCommerce's own filter, read so the re-issued cookie matches the session lifetime.
            $expiration = time() + (int) apply_filters('wc_session_expiration', 60 * 60 * 48); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

            $this->setCookieSameSite(
                $wooCommerceCookieKey,
                $cookieValue,
                $expiration,
                COOKIEPATH ?: '/',
                COOKIE_DOMAIN ?: '',
                true,
                true
            );
        }
    }

    private function findWooCommerceCookieKey()
    {
        $prefix = 'wp_woocommerce_session_';
        foreach ($_COOKIE as $name => $value) {
            if (stripos($name, $prefix) === 0) {
                return $name;
            }
        }

        return null;
    }

    private function setCookieSameSite($name, $value, $expire, $path, $domain, $secure, $httpOnly)
    {
        $options = [
            'expires' => $expire,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => $httpOnly,
            'samesite' => 'None'
        ];

        if (PHP_VERSION_ID < 70300) {
            setcookie($name, $value, $expire, "$path; samesite=None", $domain, $secure, $httpOnly);
        } else {
            setcookie($name, $value, $options);
        }
    }
}