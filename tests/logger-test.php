<?php
/**
 * Logger checks without WordPress: messages go to wc_get_logger() with the right level and
 * source, buyer PII is masked, and nothing is written to disk by the plugin.
 *
 * Run: php tests/logger-test.php
 */

defined('ABSPATH') || define('ABSPATH', __DIR__.'/');

require_once __DIR__.'/../includes/Common/Interfaces/LoggerInterface.php';
require_once __DIR__.'/../includes/Common/Abstracts/AbstractLogger.php';
require_once __DIR__.'/../includes/Common/Helpers/Logger.php';

use Iyzico\IyzipayWoocommerce\Common\Helpers\Logger;

$GLOBALS['captured'] = [];

function wc_get_logger()
{
    return new class {
        public function log($level, $message, $context)
        {
            $GLOBALS['captured'][] = [$level, $message, $context['source'] ?? null];
        }
    };
}

$failures = 0;
function check($label, $condition)
{
    global $failures;
    echo ($condition ? 'ok   ' : 'FAIL ').$label.PHP_EOL;
    $failures += $condition ? 0 : 1;
}

$logger = new Logger();
$logger->info('plain info');
$logger->error('an error');
$logger->warn('a warning');
$logger->webhook('{"token":"abc","paymentId":"123"}');

check('info level/source', $captured[0] === ['info', 'plain info', 'iyzico']);
check('error level', $captured[1][0] === 'error');
check('warning level', $captured[2][0] === 'warning');
check('webhook source', $captured[3][2] === 'iyzico-webhook' && $captured[3][1] === '{"token":"abc","paymentId":"123"}');

$request = json_encode([
    'buyer' => [
        'name' => 'J***',
        'surname' => 'Doe',
        'email' => 'john.doe@example.com',
        'gsmNumber' => '+905551112233',
        'identityNumber' => '12345678901',
        'registrationAddress' => 'Some Street 1',
        'ip' => '203.0.113.7',
        'city' => 'Istanbul',
    ],
    'billingAddress' => ['contactName' => 'John Doe', 'address' => 'Some "quoted" Street'],
    'price' => '10.00',
]);
$logger->info('CheckoutFormInitialize Request: '.$request);
$out = end($captured)[1];

foreach (['Doe"', 'john.doe@', '5551112233', '12345678901', 'Some Street', '203.0.113', 'John Doe', 'quoted'] as $leak) {
    check('masked: '.$leak, strpos($out, $leak) === false);
}
check('already masked value kept', strpos($out, '"name":"J***"') !== false);
check('non-PII kept', strpos($out, '"city":"Istanbul"') !== false && strpos($out, '"price":"10.00"') !== false);
check('email in free text masked', Logger::redact('mail from jane@example.org failed') === 'mail from j***@example.org failed');
check('masked email untouched', Logger::redact('j***@example.org') === 'j***@example.org');

exit($failures ? 1 : 0);
