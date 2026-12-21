<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

class SignatureChecker
{
    function calculateHmacSHA256Signature($params, $secretKey): string
    {
        $dataToSign = implode(':', $params);
        $mac = hash_hmac('sha256', $dataToSign, $secretKey, true);

        return bin2hex($mac);
    }

    /**
     * Checks the signature iyzico adds to a Checkout Form / Pay with iyzico retrieve result
     * (/payment/iyzipos/checkoutform/auth/ecom/detail): HMAC-SHA256 with the secret key over
     * paymentStatus:paymentId:currency:basketId:conversationId:paidPrice:price:token.
     *
     * @param string $token Request token, used when the response does not echo it.
     *
     * @return bool|null null when the response carries no signature.
     */
    public function verifyCheckoutFormResult($checkoutFormResult, string $secretKey, string $token = ''): ?bool
    {
        $signature = strtolower(trim((string) $checkoutFormResult->getSignature()));

        if ($signature === '') {
            return null;
        }

        $responseToken = (string) $checkoutFormResult->getToken();

        $expected = $this->calculateHmacSHA256Signature([
            (string) $checkoutFormResult->getPaymentStatus(),
            (string) $checkoutFormResult->getPaymentId(),
            (string) $checkoutFormResult->getCurrency(),
            (string) $checkoutFormResult->getBasketId(),
            (string) $checkoutFormResult->getConversationId(),
            $this->formatAmount($checkoutFormResult->getPaidPrice()),
            $this->formatAmount($checkoutFormResult->getPrice()),
            $responseToken !== '' ? $responseToken : $token,
        ], $secretKey);

        return hash_equals($expected, $signature);
    }

    /**
     * iyzico signs amounts without trailing zeros (10.50 -> 10.5, 50.00 -> 50). number_format keeps
     * this independent of PHP's precision setting, unlike a float-to-string cast (19.989999999999998).
     * Decimals are capped so the result never exceeds the 15 significant digits a float holds exactly;
     * a fixed 8 decimals prints binary noise from 33,554,432.00 up (99999999.99 -> 99999999.98999999).
     */
    public function formatAmount($amount): string
    {
        if (!is_numeric($amount)) {
            return (string) $amount;
        }

        $amount = (float) $amount;
        $decimals = max(0, min(8, 15 - strlen((string) (int) abs($amount))));

        return rtrim(rtrim(number_format($amount, $decimals, '.', ''), '0'), '.');
    }
}
