<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Common\Abstracts\AbstractLogger;

class Logger extends AbstractLogger
{
    public function info(string $message): void
    {
        $this->log('info', $message);
    }

    public function error(string $message): void
    {
        $this->log('error', $message);
    }

    public function warn(string $message): void
    {
        $this->log('warning', $message);
    }

    public function webhook(string $message): void
    {
        $this->log('info', $message, self::WEBHOOK_SOURCE);
    }
}
