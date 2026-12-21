<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use Iyzipay\Model\AmountBaseRefund;
use Iyzipay\Options;
use Iyzipay\Request\AmountBaseRefundRequest;
use Throwable;
use WC_Order;
use WP_Error;

class RefundProcessor
{
    // Written by PaymentProcessor::completePayment(); 'processed' means no payment ID was returned.
    private const PROCESSED_PAYMENT_META = '_iyzico_processed_payment_id';

    private $logger;
    private $databaseManager;
    private $priceHelper;
    private $checkoutSettings;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->databaseManager = new DatabaseManager();
        $this->priceHelper = new PriceHelper();
        $this->checkoutSettings = new CheckoutSettings();
    }

    public function refund($orderId, $amount)
    {
        $ipAddress = '127.0.0.1';

        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ipAddress = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }

        $wcOrder = wc_get_order($orderId);
        $isSave = $this->checkoutSettings->findByKey('request_log_enabled');

        if (!$wcOrder instanceof WC_Order) {
            $this->logger->error('RefundProcessor: Order not found for order id '.$orderId);

            return new WP_Error('iyzico_refund_failed', __('iyzico payment record not found for this order.', 'iyzico-woocommerce'));
        }

        $payment = $this->findPayment($wcOrder);

        if (is_wp_error($payment)) {
            return $payment;
        }

        $paymentId = $payment['payment_id'];
        $conversationId = $payment['conversation_id'];

        if (is_null($amount)) {
            $amount = $payment['total_amount'] ?? $wcOrder->get_total();
        }

        $options = $this->create_options();

        $request = new AmountBaseRefundRequest();
        $request->setPaymentId($paymentId);
        $request->setConversationId($conversationId !== '' ? $conversationId : null);
        $request->setPrice($this->priceHelper->priceParser($amount));
        $request->setIp($ipAddress);

        $isSave === 'yes' ? $this->logger->info("AmountBaseRefund Request: ".$request->toJsonString()) : null;

        try {
            $response = AmountBaseRefund::create($request, $options);
        } catch (Throwable $e) {
            // The SDK's refund mapper throws on an empty or non-JSON body (transport
            // failure, timeout), when iyzico may already have executed the refund.
            $this->logger->error('RefundProcessor: Refund response unreadable for order '.$orderId.': '.$e->getMessage().$this->transportError());

            return $this->refundResultUnknown($wcOrder, $paymentId, $amount);
        }

        $isSave === 'yes' ? $this->logger->info("AmountBaseRefund Response: ".$response->getRawResult()) : null;

        $status = strtolower((string) $response->getStatus());

        if ($status === 'success') {
            $wcOrder->add_order_note(
            /* translators: %s: refunded amount */
                sprintf(__('Refunded %s', 'iyzico-woocommerce'), $amount)
            );

            $this->logger->info('RefundProcessor: Refund successful for order '.$orderId);

            return true;
        }

        if ($status !== 'failure') {
            // No status means no readable answer from iyzico: the refund may or may not have happened.
            $this->logger->error('RefundProcessor: Refund result unknown for order '.$orderId.$this->transportError());

            return $this->refundResultUnknown($wcOrder, $paymentId, $amount);
        }

        $errorMessage = $response->getErrorMessage() ?: __('Refund failed.', 'iyzico-woocommerce');
        $this->logger->error('RefundProcessor: Refund failed for order '.$orderId.': '.$response->getErrorCode().' '.$errorMessage);

        return new WP_Error(
            'iyzico_refund_failed',
            /* translators: %s: error message returned by iyzico */
            sprintf(__('iyzico refund failed: %s', 'iyzico-woocommerce'), $errorMessage)
        );
    }

    /**
     * Resolves the iyzico payment to refund. The order's own payment ID (set by
     * completePayment()) wins; the table supplies conversation_id and, when the
     * order has no payment ID, the payment ID itself. This also covers
     * webhook-first settles and older rows whose payment_id was never written.
     *
     * @return array{payment_id: string, conversation_id: string, total_amount: mixed}|WP_Error
     */
    private function findPayment(WC_Order $order)
    {
        $orderId = (int) $order->get_id();
        $orderPaymentId = $this->getOrderPaymentId($order);
        $row = $this->databaseManager->findPaymentRowForRefund($orderId, $orderPaymentId);

        if (is_array($row) && ($orderPaymentId === '' || (string) $row['payment_id'] === $orderPaymentId)) {
            return [
                'payment_id' => (string) $row['payment_id'],
                'conversation_id' => (string) ($row['conversation_id'] ?? ''),
                'total_amount' => $row['total_amount'] ?? null,
            ];
        }

        if ($orderPaymentId === '') {
            $this->logger->error('RefundProcessor: Payment ID missing for order id '.$orderId);

            return new WP_Error('iyzico_refund_failed', __('iyzico payment ID not found for this order.', 'iyzico-woocommerce'));
        }

        if (is_array($row)) {
            $this->logger->warn('RefundProcessor: order '.$orderId.' records payment '.$orderPaymentId.' but its table row holds '.$row['payment_id'].'; refunding the order\'s payment');
        }

        $latestRow = $this->databaseManager->findOrderByOrderId($orderId);

        return [
            'payment_id' => $orderPaymentId,
            'conversation_id' => is_array($latestRow) ? (string) ($latestRow['conversation_id'] ?? '') : '',
            'total_amount' => is_array($latestRow) ? ($latestRow['total_amount'] ?? null) : null,
        ];
    }

    private function getOrderPaymentId(WC_Order $order): string
    {
        $processedPaymentId = (string) $order->get_meta(self::PROCESSED_PAYMENT_META);

        if ($processedPaymentId !== '' && $processedPaymentId !== 'processed') {
            return $processedPaymentId;
        }

        return (string) $order->get_transaction_id();
    }

    /**
     * WooCommerce deletes the refund record on WP_Error, so the merchant is told
     * to check iyzico before retrying instead of risking a second refund.
     */
    private function refundResultUnknown(WC_Order $order, string $paymentId, $amount): WP_Error
    {
        $order->add_order_note(
            '<strong>'.sprintf(
                /* translators: 1: refund amount, 2: iyzico payment ID */
                esc_html__('iyzico refund result unknown for %1$s (payment ID %2$s): no valid response was received from iyzico. Confirm the refund in the iyzico merchant panel before retrying, or the amount may be refunded twice.', 'iyzico-woocommerce'),
                esc_html((string) $amount),
                esc_html($paymentId)
            ).'</strong>'
        );

        return new WP_Error(
            'iyzico_refund_unknown',
            __('iyzico refund result unknown: no valid response was received from iyzico. Confirm the refund in the iyzico merchant panel before retrying.', 'iyzico-woocommerce')
        );
    }

    private function transportError(): string
    {
        if (class_exists(IyzicoHttpClient::class) && method_exists(IyzicoHttpClient::class, 'lastError')) {
            $error = IyzicoHttpClient::lastError();

            if (is_string($error) && $error !== '') {
                return ' (transport error: '.$error.')';
            }
        }

        return '';
    }

    protected function create_options(): Options
    {
        $options = new Options();
        $options->setApiKey($this->checkoutSettings->findByKey('api_key'));
        $options->setSecretKey($this->checkoutSettings->findByKey('secret_key'));
        // H5: never the raw stored host (see CheckoutSettings::getApiBaseUrl()).
        $options->setBaseUrl($this->checkoutSettings->getApiBaseUrl());

        return $options;
    }
}
