<?php

namespace Iyzico\IyzipayWoocommerce\Common\Abstracts;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Common\Interfaces\LoggerInterface;

/**
 * Logs go through WooCommerce's logger (wc_get_logger()), never to files the plugin writes itself.
 *
 * WooCommerce stores them in its own protected location (hashed file names under wc-logs/, or the
 * database handler), applies its retention setting and shows them under WooCommerce > Status > Logs
 * with the "iyzico" and "iyzico-webhook" sources. Every message is passed through redact() first,
 * so buyer contact data that reaches a log line is masked even if a caller forgot to mask it.
 */
abstract class AbstractLogger implements LoggerInterface
{
    public const SOURCE = 'iyzico';
    public const WEBHOOK_SOURCE = 'iyzico-webhook';

    /** JSON keys whose string values are buyer PII and are masked wherever they appear. */
    private const SENSITIVE_KEYS = [
        'surname',
        'email',
        'buyerEmail',
        'gsmNumber',
        'phone',
        'identityNumber',
        'registrationAddress',
        'address',
        'contactName',
        'ip',
        'buyerIp',
        'cardHolderName',
        'cardNumber',
        'cvc',
    ];

    abstract public function info(string $message);

    abstract public function error(string $message);

    abstract public function warn(string $message);

    abstract public function webhook(string $message);

    /**
     * @param string $level  A PSR-3 / WC_Log_Levels level.
     * @param string $source WooCommerce log source (file name prefix / source column).
     */
    protected function log(string $level, string $message, string $source = self::SOURCE): void
    {
        // WooCommerce is a required plugin; without it there is no safe place to write to.
        if (!function_exists('wc_get_logger')) {
            return;
        }

        $logger = wc_get_logger();
        if (!is_object($logger) || !method_exists($logger, 'log')) {
            return;
        }

        $logger->log($level, static::redact($message), ['source' => $source]);
    }

    /**
     * Masks buyer PII in a log message: values of SENSITIVE_KEYS in JSON fragments, and any other
     * e-mail address. Already-masked values (e.g. "J***") are left recognisable.
     */
    public static function redact(string $message): string
    {
        $keys = implode('|', array_map(static function ($key) {
            return preg_quote($key, '/');
        }, self::SENSITIVE_KEYS));

        $message = (string) preg_replace_callback(
            '/("(?:'.$keys.')"\s*:\s*")((?:[^"\\\\]|\\\\.)*)(")/i',
            static function ($matches) {
                return $matches[1].self::maskString($matches[2]).$matches[3];
            },
            $message
        );

        return (string) preg_replace_callback(
            '/([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*(@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})/',
            static function ($matches) {
                return $matches[1].'***'.$matches[2];
            },
            $message
        );
    }

    private static function maskString(string $value): string
    {
        if ($value === '' || $value === 'UNKNOWN' || substr($value, -3) === '***') {
            return $value;
        }

        return mb_substr($value, 0, 1).'***';
    }

    /**
     * Deletes the log folders written by earlier versions: log_files/ inside the plugin folder
     * (web-reachable on servers that ignore .htaccess) and the uploads/iyzico-logs-<hash>/ folder.
     * Their content is not copied anywhere: it may hold unmasked buyer data. Symlinks are removed
     * as links and never followed.
     */
    public static function deleteLegacyLogFiles(): void
    {
        $dirs = [IYZICO_PLUGIN_PATH.'/log_files'];

        $uploadDir = wp_upload_dir(null, false);
        if (empty($uploadDir['error']) && !empty($uploadDir['basedir'])) {
            foreach ((array) glob(trailingslashit($uploadDir['basedir']).'iyzico-logs-*') as $dir) {
                if (is_string($dir) && preg_match('/^iyzico-logs-[A-Za-z0-9]{16}$/', basename($dir))) {
                    $dirs[] = $dir;
                }
            }
        }

        foreach ($dirs as $dir) {
            self::deleteTree($dir);
        }
    }

    private static function deleteTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = untrailingslashit($dir).'/'.$entry;
            if (is_dir($path) && !is_link($path)) {
                self::deleteTree($path);
            } else {
                wp_delete_file($path);
            }
        }

        global $wp_filesystem;
        if (empty($wp_filesystem)) {
            require_once ABSPATH.'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if (!empty($wp_filesystem)) {
            $wp_filesystem->rmdir($dir);
        }
    }
}
