<?php

namespace Iyzico\IyzipayWoocommerce\Common\Interfaces;

defined('ABSPATH') || exit;

interface LoggerInterface
{
    public function info(string $message);

    public function error(string $message);

    public function warn(string $message);
}
