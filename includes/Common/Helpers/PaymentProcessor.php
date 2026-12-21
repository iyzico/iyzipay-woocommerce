<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Exception;
use Iyzico\IyzipayWoocommerce\Checkout\CheckoutSettings;
use Iyzico\IyzipayWoocommerce\Database\DatabaseManager;
use Iyzipay\Model\CheckoutForm as CheckoutFormModel;
use Iyzipay\Options;
use Iyzipay\Request\RetrieveCheckoutFormRequest;
use Throwable;
use WC_Order;
use WC_Order_Item_Fee;
use WP_Error;
use WP_REST_Response;

class PaymentProcessor
{
    /**
     * Order meta holding the iyzico payment ID that has already been completed for the order.
     * Used to make callback and webhook processing idempotent.
     */
    private const PROCESSED_PAYMENT_META = '_iyzico_processed_payment_id';
    private const INSTALLMENT_PAYMENT_META = '_iyzico_installment_fee_payment_id';
    // Order item meta naming the iyzico payment an installment fee line was booked for.
    private const FEE_ITEM_PAYMENT_META = '_iyzico_payment_id';
    // Payment IDs already reported as not applied (a second payment on a settled order, or one named
    // when another payment completed the order), so replays add no notes.
    private const DUPLICATE_PAYMENTS_META = '_iyzico_duplicate_payment_ids';
    // Payment IDs held for the merchant because they did not match the order (H1). Never applied, so
    // they do not make a later matching payment a duplicate; replays of them change nothing.
    private const HELD_PAYMENTS_META = '_iyzico_held_payment_ids';
    // "<payment ID>:<fraud status>" of each payment iyzico still reviews (0) or rejected (-1), one entry
    // per payment, each state noted once (see getFraudReviewStates()).
    private const FRAUD_REVIEW_META = '_iyzico_fraud_review_payment';
    // Payment whose "Payment ID / Conversation ID" note was added, so retries do not add it again.
    private const NOTED_PAYMENT_META = '_iyzico_noted_payment_id';
    // Failed payment whose reason was noted on the order, so a repeated callback does not note it again.
    private const FAILED_NOTED_PAYMENT_META = '_iyzico_failed_noted_payment_id';

    // Seconds between two retrieves for the same callback token, and for the same webhook token.
    private const CALLBACK_RETRIEVE_INTERVAL = 10;
    private const WEBHOOK_RETRIEVE_INTERVAL = 10;
    // Seconds before a warning about a request anyone can send (no, unknown or repeated token) is logged again.
    private const REPEATED_WARNING_INTERVAL = 300;
    // Set while an order waits for a payment result the callback could not confirm (thank-you
    // notice; also keeps WooCommerce from cancelling the order as unpaid meanwhile).
    private const UNCONFIRMED_TRANSIENT = 'iyzico_unconfirmed_';

    // WP-Cron event that asks iyzico again for a callback result that could not be confirmed.
    public const RECHECK_HOOK = 'iyzico_recheck_payment';
    // Seconds before each re-check; the next one is scheduled only when the previous ends without a result.
    private const RECHECK_DELAYS = [120, 600, 1800];

    private const GATEWAY_IDS = ['iyzico', 'pwi'];

    /**
     * Post-payment statuses a merchant may choose instead of WooCommerce's default.
     */
    private const ALLOWED_STATUS_OVERRIDES = ['processing', 'on-hold', 'completed'];

    private const LOCK_TTL = 60;

    // Long enough for a webhook holding the lock to finish payment_complete() and its emails.
    private const CALLBACK_LOCK_WAIT = 20;
    private const WEBHOOK_LOCK_WAIT = 5;

    protected $logger;
    protected $checkoutSettings;
    protected $databaseManager;
    protected $signatureChecker;

    // Value this request wrote into each lock row it holds, keyed by order ID.
    private $lockValues = [];


    public function __construct()
    {
        $this->logger = new Logger();
        $this->checkoutSettings = new CheckoutSettings();
        $this->databaseManager = new DatabaseManager();
        $this->signatureChecker = new SignatureChecker();
    }

    public function processCallback(): void
    {
        $orderId = 0;
        $token = '';

        try {
            $token = $this->getCallbackToken();

            // Anyone can send these requests, so they are not logged one line each.
            if ($token === '') {
                $this->warnRateLimited('iyzico_warn_callback_ignored', 'PaymentProcessor: callback ignored, no token');
                $this->redirectToPaymentPage(esc_html__(
                    "Payment token is missing. Please try again or contact the store owner if the problem persists.",
                    "iyzico-woocommerce"
                ));
            }

            $iyziOrder = $this->databaseManager->findOrderByToken($token);

            // Only tokens this store minted reach iyzico, so a random POST spends no signed API call
            // and another store's payment cannot settle an order here by its basketId. Whoever holds
            // a known token can still POST it: it is retrieved at most once per
            // CALLBACK_RETRIEVE_INTERVAL, and not at all once its payment is recorded on the order.
            if (!is_array($iyziOrder) || (int) $iyziOrder['order_id'] <= 0) {
                $this->warnRateLimited('iyzico_warn_callback_ignored', 'PaymentProcessor: callback ignored, unknown token '.substr($token, 0, 12));
                $this->redirectToPaymentPage(__(
                    'Your payment could not be matched to an order. If you were charged, please contact the store.',
                    'iyzico-woocommerce'
                ));
            }

            $orderId = (int) $iyziOrder['order_id'];
            $this->redirectIfPaymentRecorded($orderId, $iyziOrder);
            $this->throttleCallbackRetrieve($token, $orderId);

            $conversationId = (string) ($iyziOrder['conversation_id'] ?? '');
            $checkoutFormResult = $this->retrieveCallbackResult($token, $conversationId, $orderId);

            if ($checkoutFormResult === null) {
                $this->redirectUnconfirmed($orderId, $token);
            }

            $this->settleCallback($orderId, $token, $checkoutFormResult);
        } catch (Throwable $e) {
            // Also errors from WooCommerce or other plugins' order hooks, which may run after the payment was applied.
            $this->handleException($e, $orderId, $token);
        }
    }

    /**
     * The token's payment is already applied to the order (or held for the merchant, or reported
     * as a duplicate): nothing is left to settle, so iyzico is not asked again. Callback and
     * webhook both book the card details, so whichever came first left nothing for this request.
     */
    private function redirectIfPaymentRecorded(int $orderId, array $iyziOrder): void
    {
        $rowPaymentId = (string) ($iyziOrder['payment_id'] ?? '');

        if ($rowPaymentId === '') {
            return;
        }

        $order = $this->loadFreshOrder($orderId);

        if (!$order) {
            return;
        }

        if ($this->isRecordedPayment($order, $rowPaymentId)) {
            $this->redirectToOrderReceived($order);
        }
    }

    /**
     * The token row's payment is already on the order: applied, held for the merchant or reported
     * as a duplicate. Replays of it change nothing.
     */
    private function isRecordedPayment(WC_Order $order, string $rowPaymentId): bool
    {
        return $rowPaymentId !== ''
            && ((string) $order->get_meta(self::PROCESSED_PAYMENT_META) === $rowPaymentId
                || $this->isHeldPayment($order, $rowPaymentId)
                || $this->isReportedDuplicate($order, $rowPaymentId));
    }

    /**
     * Logs a warning at most once per REPEATED_WARNING_INTERVAL for $key: requests anyone can send
     * must not be able to rotate the plugin's logs, and the entries that matter, away.
     */
    private function warnRateLimited(string $key, string $message): void
    {
        if (get_transient($key) !== false) {
            return;
        }

        set_transient($key, time(), self::REPEATED_WARNING_INTERVAL);
        $this->logger->warn($message.' (repeats not logged for '.self::REPEATED_WARNING_INTERVAL.' s)');
    }

    /**
     * A token POSTed again within CALLBACK_RETRIEVE_INTERVAL gets the order page without a new
     * signed retrieve; the request that retrieved it, or the webhook, settles the order.
     *
     * @throws Exception
     */
    private function throttleCallbackRetrieve(string $token, int $orderId): void
    {
        $throttleKey = 'iyzico_callback_'.md5($token);

        if (get_transient($throttleKey) === false) {
            set_transient($throttleKey, time(), self::CALLBACK_RETRIEVE_INTERVAL);

            return;
        }

        $this->warnRateLimited(
            'iyzico_warn_callback_repeat_'.$orderId,
            'PaymentProcessor: callback for order '.$orderId.' repeated within '.self::CALLBACK_RETRIEVE_INTERVAL.' s; iyzico not asked again.'
        );

        $order = $this->loadFreshOrder($orderId);

        if (!$order) {
            throw new Exception(esc_html__("Order not found.", "iyzico-woocommerce"));
        }

        // The first request may still be waiting for iyzico or end in a failure the browser never sees.
        $this->redirectToOrderReceived($order, $order->has_status('pending') && !$this->isSettled($order));
    }

    /**
     * @return string '' when the request carries no token.
     */
    private function getCallbackToken(): string
    {
        $token = '';

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (isset($_POST['token']) && is_string($_POST['token'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $token = sanitize_text_field(wp_unslash($_POST['token']));
        }

        return $token;
    }

    /**
     * @return CheckoutFormModel|null null when the SDK could not map iyzico's answer at all.
     */
    private function retrieveCheckoutForm($token, $conversationId)
    {
        $options = $this->createOptions();
        $request = new RetrieveCheckoutFormRequest();

        $request->setToken($token);
        $request->setConversationId($conversationId);

        try {
            return CheckoutFormModel::retrieve($request, $options);
        } catch (Throwable $e) {
            $this->logger->error('PaymentProcessor: CheckoutForm retrieve failed: '.$e->getMessage().$this->transportError());

            return null;
        }
    }

    /**
     * Asks iyzico once more when the first answer is not a payment verdict.
     *
     * @return CheckoutFormModel|null null when the result is still unknown.
     */
    private function retrieveCallbackResult(string $token, string $conversationId, int $orderId)
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $checkoutFormResult = $this->retrieveCheckoutForm($token, $conversationId);

            if ($checkoutFormResult !== null) {
                $this->logCheckoutFormResult($orderId, $checkoutFormResult);

                if ($this->isPaymentVerdict($checkoutFormResult)) {
                    return $checkoutFormResult;
                }
            }

            $this->logger->warn(sprintf(
                'PaymentProcessor: payment result for order %d not confirmed by iyzico (attempt %d): status=%s errorCode=%s errorMessage=%s%s',
                $orderId,
                $attempt,
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getStatus() : '',
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getErrorCode() : '',
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getErrorMessage() : '',
                $this->transportError()
            ));

            if ($attempt === 1) {
                usleep(500000);
            }
        }

        return null;
    }

    /**
     * A verdict is an answer about the payment itself: a "success" envelope carrying a
     * paymentStatus, or a FAILURE paymentStatus. A "failure" envelope without a paymentStatus
     * is an API error (system error, rate limit), and an empty one a transport failure.
     */
    private function isPaymentVerdict($checkoutFormResult): bool
    {
        $status = strtoupper((string) $checkoutFormResult->getStatus());
        $paymentStatus = strtoupper((string) $checkoutFormResult->getPaymentStatus());

        if ($paymentStatus === 'FAILURE') {
            return true;
        }

        return $status === 'SUCCESS' && $paymentStatus !== '';
    }

    private function logCheckoutFormResult(int $orderId, $checkoutFormResult): void
    {
        if ($this->checkoutSettings->findByKey('request_log_enabled') !== 'yes') {
            return;
        }

        $this->logger->info(sprintf(
            'CheckoutForm Result: orderId=%s paymentId=%s conversationId=%s status=%s paymentStatus=%s',
            $orderId,
            (string) $checkoutFormResult->getPaymentId(),
            (string) $checkoutFormResult->getConversationId(),
            (string) $checkoutFormResult->getStatus(),
            (string) $checkoutFormResult->getPaymentStatus()
        ));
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

    protected function createOptions(): Options
    {
        $options = new Options();
        $options->setApiKey($this->checkoutSettings->findByKey('api_key'));
        $options->setSecretKey($this->checkoutSettings->findByKey('secret_key'));
        // H5: never the raw stored host (see CheckoutSettings::getApiBaseUrl()).
        $options->setBaseUrl($this->checkoutSettings->getApiBaseUrl());

        return $options;
    }

    /**
     * Reads the order from the database rather than from a copy cached before the lock was
     * taken (HPOS order cache and HPOS data caching, or the post/meta object cache with posts
     * storage, where WooCommerce keeps the order meta in its own object-meta cache besides
     * WordPress' post meta).
     */
    private function loadFreshOrder(int $orderId): ?WC_Order
    {
        if ($orderId <= 0) {
            return null;
        }

        $orderCacheClass = 'Automattic\\WooCommerce\\Caches\\OrderCache';

        if (function_exists('wc_get_container') && class_exists($orderCacheClass)) {
            try {
                wc_get_container()->get($orderCacheClass)->remove($orderId);
            } catch (Throwable $e) {
                $this->logger->warn('PaymentProcessor: order cache eviction failed for order '.$orderId.': '.$e->getMessage());
            }
        }

        // HPOS data caching (a WooCommerce feature setting) keeps the order row and its meta in
        // cache groups of their own; WooCommerce returns at once when that feature is off.
        $ordersDataStoreClass = 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';

        if (function_exists('wc_get_container') && class_exists($ordersDataStoreClass)) {
            try {
                $ordersDataStore = wc_get_container()->get($ordersDataStoreClass);

                if (method_exists($ordersDataStore, 'clear_cached_data')) {
                    $ordersDataStore->clear_cached_data([$orderId]);
                }
            } catch (Throwable $e) {
                $this->logger->warn('PaymentProcessor: order data cache eviction failed for order '.$orderId.': '.$e->getMessage());
            }
        }

        clean_post_cache($orderId);

        if (class_exists('WC_Cache_Helper') && method_exists('WC_Cache_Helper', 'invalidate_cache_group')) {
            \WC_Cache_Helper::invalidate_cache_group('object_'.$orderId);
        }

        $order = wc_get_order($orderId);

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * Callback for a verdict. Every order change happens inside the order lock, and the
     * customer is redirected only after the lock is released (exit skips finally blocks).
     *
     * @throws Exception
     */
    private function settleCallback(int $orderId, string $token, $checkoutFormResult): void
    {
        $paymentStatus = strtoupper((string) $checkoutFormResult->getPaymentStatus());

        if (!$this->acquireLock($orderId, self::CALLBACK_LOCK_WAIT)) {
            $this->handleCallbackLockTimeout($orderId, $token, $checkoutFormResult);

            return;
        }

        try {
            $order = $this->loadFreshOrder($orderId);

            if (!$order) {
                throw new Exception(esc_html__("Order not found.", "iyzico-woocommerce"));
            }

            $this->updateIyziOrder($token, $checkoutFormResult);

            $this->enrichOrder($order, $checkoutFormResult, true);

            $this->updateOrder($checkoutFormResult, $order, $token);
        } finally {
            $this->releaseLock($orderId);
        }

        if ($paymentStatus === 'FAILURE' && $this->canDemote($order)) {
            $this->redirectToPaymentPage($this->getFailureMessage($checkoutFormResult), $order);
        }

        $this->redirectToOrderReceived($order);
    }

    /**
     * Another request (usually the webhook) held the order past the wait. The token's own row is
     * still recorded (row writes are atomic and payment_id is write-once), and the merchant gets
     * a note with what the callback could not apply instead of losing it silently.
     *
     * @throws Exception
     */
    private function handleCallbackLockTimeout(int $orderId, string $token, $checkoutFormResult): void
    {
        $this->logger->warn('PaymentProcessor: callback could not lock order '.$orderId.'; order update skipped.');

        $this->updateIyziOrder($token, $checkoutFormResult);

        $order = $this->loadFreshOrder($orderId);

        if (!$order) {
            throw new Exception(esc_html__("Order not found.", "iyzico-woocommerce"));
        }

        $isFailure = strtoupper((string) $checkoutFormResult->getPaymentStatus()) === 'FAILURE';

        // A failed attempt on an already paid order changes nothing and needs no note.
        if (!$isFailure || !$this->isSettled($order)) {
            $order->add_order_note(sprintf(
                /* translators: 1: iyzico payment ID, 2: iyzico payment status, 3: paid amount, 4: number of installments */
                __('The iyzico payment result could not be applied because another request was updating this order. iyzico result: payment ID %1$s, payment status %2$s, paid amount %3$s, installments %4$s. If the order status, installment fee or card details are missing, check the payment in the iyzico merchant panel.', 'iyzico-woocommerce'),
                (string) $checkoutFormResult->getPaymentId(),
                (string) $checkoutFormResult->getPaymentStatus(),
                (string) $checkoutFormResult->getPaidPrice(),
                (string) $checkoutFormResult->getInstallment()
            ), 0, true);
        }

        if ($isFailure && $this->canDemote($order)) {
            // A repeat of this callback may have flagged the order as unconfirmed meanwhile.
            delete_transient(self::UNCONFIRMED_TRANSIENT.$orderId);
            $this->redirectToPaymentPage($this->getFailureMessage($checkoutFormResult), $order);
        }

        $unconfirmed = !$isFailure && !$this->isSettled($order);

        // The lock holder may have been busy with another payment: the order is asked about again later.
        if ($unconfirmed) {
            $this->scheduleRecheck($orderId, $token, 0);
        }

        $this->redirectToOrderReceived($order, $unconfirmed);
    }

    /**
     * No verdict after the retry: nothing is written, the merchant gets a note and the customer
     * a neutral page, since the payment may have been taken. The webhook, or the re-checks
     * scheduled here when no webhook arrives, settle the order.
     *
     * @throws Exception
     */
    private function redirectUnconfirmed(int $orderId, string $token): void
    {
        $order = $this->loadFreshOrder($orderId);

        if (!$order) {
            throw new Exception(esc_html__("Order not found.", "iyzico-woocommerce"));
        }

        // An order the webhook already settled needs neither the note nor the notice.
        $isSettled = $this->isSettled($order);

        if (!$isSettled) {
            $order->add_order_note(__(
                'The iyzico payment result could not be confirmed: no valid answer was received from iyzico. The iyzico webhook or a manual check in the iyzico merchant panel will settle this order.',
                'iyzico-woocommerce'
            ), 0, true);

            $this->scheduleRecheck($orderId, $token, 0);
        }

        $this->redirectToOrderReceived($order, !$isSettled);
    }

    private function getFailureMessage($checkoutFormResult): string
    {
        $errorMessage = (string) $checkoutFormResult->getErrorMessage();

        return $errorMessage !== '' ? $errorMessage : __('Payment failed.', 'iyzico-woocommerce');
    }

    /**
     * The message travels in the session only; PublicHooks shows it on the page with ?payment=failed.
     * An order paid through its order-pay link (created by an admin, or the cart is empty) goes
     * back there: the checkout would send an empty cart on to the cart page.
     */
    private function redirectToPaymentPage(string $errorMessage, ?WC_Order $order = null): void
    {
        global $woocommerce;

        if ($woocommerce !== null && $woocommerce->session !== null) {
            $woocommerce->session->set('iyzico_error', $errorMessage);
        }

        $paymentPageUrl = wc_get_checkout_url();

        if ($order instanceof WC_Order
            && ($order->get_created_via() === 'admin' || !function_exists('WC') || WC()->cart === null || WC()->cart->is_empty())) {
            $paymentPageUrl = $order->get_checkout_payment_url();
        }

        wp_safe_redirect(add_query_arg(['payment' => 'failed'], $paymentPageUrl));
        exit;
    }

    /**
     * Records the retrieve result on the token's own row. A row that already holds a payment ID
     * is only updated by that same payment, so a settled payment's record is never overwritten
     * by another payment or a failed attempt.
     *
     * @return string The payment status the row held before (upper case, '' when none).
     */
    private function updateIyziOrder(string $token, $checkoutFormResult): string
    {
        $paymentId = (string) $checkoutFormResult->getPaymentId();
        $row = $this->databaseManager->findOrderByToken($token);

        if (!is_array($row)) {
            return '';
        }

        $previousPaymentStatus = strtoupper((string) ($row['payment_status'] ?? ''));
        $rowPaymentId = (string) ($row['payment_id'] ?? '');

        if ($rowPaymentId !== '' && $rowPaymentId !== $paymentId) {
            $this->logger->warn('PaymentProcessor: token row of order '.$row['order_id'].' keeps payment '.$rowPaymentId.'; result for payment "'.$paymentId.'" not recorded.');

            return $previousPaymentStatus;
        }

        // total_amount stays the initialize-time order total, the reference for settlement checks.
        $this->databaseManager->updateByToken($token, [
            'status' => $checkoutFormResult->getStatus(),
            'payment_status' => $checkoutFormResult->getPaymentStatus(),
            'payment_id' => $paymentId,
        ]);

        return $previousPaymentStatus;
    }

    /**
     * Books what the order keeps from its own iyzico payment: the card details and (callback only)
     * the payment note. The callback and the webhook both run it, so the order gets them whichever
     * path settles it, also when the other never arrives. The installment fee line is booked by
     * completePayment() only when the payment completes the order or waits for iyzico's fraud
     * review, and removed again when that review rejects it or another payment pays the order, so
     * a held payment never changes the order total.
     */
    private function enrichOrder(WC_Order $order, $checkoutFormResult, bool $withPaymentNote): void
    {
        if (strtoupper((string) $checkoutFormResult->getPaymentStatus()) === 'FAILURE') {
            return;
        }

        $paymentId = (string) $checkoutFormResult->getPaymentId();
        $settledPaymentId = (string) $order->get_meta(self::PROCESSED_PAYMENT_META);
        $appliedPaymentId = $this->getAppliedPaymentId($order);

        // The order's settled payment keeps its fee line, card details and notes, also when the
        // order was paid by other means.
        if (($appliedPaymentId !== '' && $appliedPaymentId !== $paymentId)
            || $this->isReportedDuplicate($order, $paymentId)
            || $this->isPaidOtherwise($order, $paymentId)) {
            return;
        }

        // Once per payment: not when it was already applied, held, noted for fraud review or noted by
        // an earlier attempt (one WooCommerce could not complete the order with), and not on an
        // order paid before (3.5.x noted the payment itself).
        if ($withPaymentNote && $settledPaymentId === '' && !$order->get_date_paid() && !$this->isHeldOrInReview($order, $paymentId)
            && ($paymentId === '' || (string) $order->get_meta(self::NOTED_PAYMENT_META) !== $paymentId)) {
            $this->addOrderComment($checkoutFormResult, $order);
            $order->update_meta_data(self::NOTED_PAYMENT_META, $paymentId);
        }

        $this->saveCardType($checkoutFormResult, $order);
        $this->saveCardAssociation($checkoutFormResult, $order);
        $this->saveCardFamily($checkoutFormResult, $order);
        $this->saveLastFourDigits($checkoutFormResult, $order);
    }

    private function addOrderComment($checkoutFormResult, $order)
    {
        if (strtolower((string) $checkoutFormResult->getStatus()) !== 'success' || strtoupper((string) $checkoutFormResult->getPaymentStatus()) === 'FAILURE') {
            return;
        }

        $message = sprintf(
            /* translators: 1: iyzico payment ID, 2: iyzico conversation ID */
            __('Payment ID: %1$s Conversation ID: %2$s', 'iyzico-woocommerce'),
            (string) $checkoutFormResult->getPaymentId(),
            (string) $checkoutFormResult->getConversationId()
        );
        $order->add_order_note($message, 0, true);

        if ($this->checkoutSettings->getApiBaseUrl() === CheckoutSettings::SANDBOX_API_HOST) {
            $message = '<strong><p style="color:red">'.esc_html__('TEST PAYMENT', 'iyzico-woocommerce').'</p></strong>';
            $order->add_order_note($message, 0, true);
        }
    }

    /**
     * @param float $orderTotal Order total before the fee line, which reconciliation found equal to
     *                          the amount the payment form was created with.
     */
    private function checkInstallment($response, WC_Order $order, float $orderTotal)
    {
        if (!isset($response) || empty($response->getInstallment()) || $response->getInstallment() <= 1) {
            return;
        }

        if (strtoupper((string) $response->getPaymentStatus()) !== 'SUCCESS') {
            return;
        }

        $paymentId = (string) $response->getPaymentId();

        // Fee lines are added at most once per iyzico payment.
        if ($paymentId !== '' && $order->get_meta(self::INSTALLMENT_PAYMENT_META) === $paymentId) {
            return;
        }

        // 3.5.x booked the fee line without recording its payment; a replay must not book a second one.
        if ($this->isLegacyInstallmentOrder($order)) {
            return;
        }

        // The commission iyzico charged on top of the order total. That total equals the price this
        // version sends; 3.5.x sent the catalog basket sum as price, so the price is not used here.
        $paidPrice = $this->toMinorUnits($response->getPaidPrice());
        $total = $this->toMinorUnits($orderTotal);
        $installmentFee = ($paidPrice !== null && $total !== null) ? round(($paidPrice - $total) / 100, 2) : 0;

        $order->update_meta_data('iyzico_no_of_installment', $response->getInstallment());
        $order->update_meta_data(self::INSTALLMENT_PAYMENT_META, $paymentId);

        if ($installmentFee <= 0) {
            return;
        }

        // Saved by calculate_totals() below together with the fee line, the higher total and the
        // payment ID: a replay after a request that failed later still leaves this fee out of the
        // total it reconciles (getOrderTotalBeforeFee()).
        $order->update_meta_data('iyzico_installment_fee', $installmentFee);

        $itemFee = new WC_Order_Item_Fee();
        $itemFee->set_name($response->getInstallment() . " " . __(
            "Installment Commission",
            'iyzico-woocommerce'
        ));
        $itemFee->set_amount($installmentFee);
        $itemFee->set_tax_class('');
        $itemFee->set_tax_status('none');
        $itemFee->set_total($installmentFee);
        // Hidden item meta: the line of a payment that is not applied in the end is found again.
        $itemFee->add_meta_data(self::FEE_ITEM_PAYMENT_META, $paymentId, true);

        $order->add_item($itemFee);
        $order->calculate_totals(false);
    }

    /**
     * Removes the installment fee line, and its meta, of a payment that is not applied to the order:
     * one iyzico rejected in its fraud review, or one in review (or left unprocessed because
     * WooCommerce could not complete the order) that another payment replaced.
     */
    private function removeInstallmentFee(WC_Order $order, string $feePaymentId): void
    {
        $removed = false;

        foreach ($order->get_fees() as $itemId => $item) {
            if ((string) $item->get_meta(self::FEE_ITEM_PAYMENT_META) === $feePaymentId) {
                $order->remove_item($itemId);
                $removed = true;
            }
        }

        // iyzico_no_of_installment goes too: without the payment ID it marks a 3.5.x order.
        $order->delete_meta_data(self::INSTALLMENT_PAYMENT_META);
        $order->delete_meta_data('iyzico_installment_fee');
        $order->delete_meta_data('iyzico_no_of_installment');

        if ($removed) {
            $order->calculate_totals(false);
        }
    }

    /**
     * 3.5.x wrote iyzico_no_of_installment (and the fee line) but never the fee's payment ID,
     * which every later version writes together with it.
     */
    private function isLegacyInstallmentOrder(WC_Order $order): bool
    {
        return (string) $order->get_meta(self::INSTALLMENT_PAYMENT_META) === ''
            && (string) $order->get_meta('iyzico_no_of_installment') !== '';
    }

    private function saveCardType($response, $order)
    {
        if (isset($response) && !empty($response->getCardType())) {
            $order->update_meta_data('iyzico_card_type', $response->getCardType());
        }
    }

    private function saveCardAssociation($response, $order)
    {
        if (isset($response) && !empty($response->getCardAssociation())) {
            $order->update_meta_data('iyzico_card_association', $response->getCardAssociation());
        }
    }

    private function saveCardFamily($response, $order)
    {
        if (isset($response) && !empty($response->getCardFamily())) {
            $order->update_meta_data('iyzico_card_family', $response->getCardFamily());
        }
    }

    private function saveLastFourDigits($response, $order)
    {
        if (isset($response) && !empty($response->getBinNumber())) {
            $order->update_meta_data('iyzico_last_four_digits', $response->getLastFourDigits());
        }
    }

    private function updateOrder($checkoutFormResult, WC_Order $order, string $token)
    {
        $paymentStatus = strtoupper((string) $checkoutFormResult->getPaymentStatus());
        $status = strtoupper((string) $checkoutFormResult->getStatus());

        if ($paymentStatus === 'SUCCESS' && $status === 'SUCCESS') {
            $completed = $this->completePayment($order, $checkoutFormResult, $token);

            if ($completed === false) {
                // Already settled (e.g. by the webhook) or held: keep the card details added above.
                $order->save();
            } elseif ($completed === null) {
                // WooCommerce could not complete the order: it is asked about again later.
                $this->scheduleRecheck($order->get_id(), $token, 0);
            }
            return;
        }

        // Only the order's current iyzico attempt may move it: an older payment form's result
        // (a second tab, a replayed callback) must not fail, hold or revive the order.
        $mayDemote = $this->canDemote($order) && $this->isCurrentAttempt($order, $token);

        if ($paymentStatus === 'FAILURE') {
            if ($mayDemote) {
                $failureMessage = $this->getFailureMessage($checkoutFormResult);
                $paymentId = (string) $checkoutFormResult->getPaymentId();
                $alreadyNoted = $paymentId !== '' && (string) $order->get_meta(self::FAILED_NOTED_PAYMENT_META) === $paymentId;

                if ($paymentId !== '') {
                    $order->update_meta_data(self::FAILED_NOTED_PAYMENT_META, $paymentId);
                }

                if (!$order->has_status('failed')) {
                    $order->update_status('failed', $failureMessage);
                } else {
                    // A retry from the order-pay page failed again: update_status() adds no note
                    // when the status does not change, so the reason is noted here, once per payment.
                    if (!$alreadyNoted) {
                        $order->add_order_note($failureMessage);
                    }
                    $order->save();
                }
                // A repeat of this callback may have flagged the order as unconfirmed meanwhile.
                delete_transient(self::UNCONFIRMED_TRANSIENT.$order->get_id());
            }
            return;
        }

        if ($paymentStatus === "INIT_BANK_TRANSFER" && $status === "SUCCESS" && $mayDemote) {
            $order->update_status("on-hold");
            $orderMessage = __('iyzico Bank transfer/EFT payment is pending.', 'iyzico-woocommerce');
            $order->add_order_note($orderMessage, 0, true);
        }

        if ($paymentStatus === "PENDING_CREDIT" && $status === "SUCCESS" && $mayDemote) {
            $order->update_status("on-hold");
            $orderMessage = __('The shopping credit transaction has been initiated.', 'iyzico-woocommerce');
            $order->add_order_note($orderMessage, 0, true);
        }

        $order->save();
    }

    /**
     * Completes the payment through WooCommerce's paid-order lifecycle exactly once per iyzico payment.
     *
     * The callback and both webhook paths settle only through here, with the retrieved result and
     * its token. A different payment on a settled order or on an order paid by other means, a
     * payment that does not match the order or its response signature, and a payment iyzico still
     * reviews for fraud are put on hold for the merchant instead. Only a completed payment becomes
     * the order's processed payment; it and a payment in fraud review (which matched the order)
     * book their installment fee line, which leaves the order again when the review rejects the
     * payment or another payment completes the order. An order the customer switched to another
     * payment method meanwhile gets its iyzico payment method back when the payment completes it.
     *
     * @param string $note Added only when the payment completes the order.
     *
     * @return bool|null true when this call recorded the payment (completed or held), false when it
     *                   was already processed or held, or is a second payment on a settled order or
     *                   on an order paid by other means; null when WooCommerce could not complete
     *                   the order: the payment is left unprocessed and the caller queues the next
     *                   re-check (scheduleRecheck()).
     */
    private function completePayment(
        WC_Order $order,
        $checkoutFormResult,
        string $token,
        string $note = ''
    ): ?bool {
        $paymentId = (string) $checkoutFormResult->getPaymentId();

        // A held payment, or one reported as a duplicate, was reported once; its replays change
        // nothing, also after the duplicate report put the order on hold.
        if ($this->isHeldPayment($order, $paymentId) || $this->isReportedDuplicate($order, $paymentId)) {
            return false;
        }

        // Only a payment the order was settled with makes another one a duplicate; a held one, or
        // one in fraud review, only once the merchant marked the order paid.
        $settledPaymentId = $this->getAppliedPaymentId($order);

        if ($settledPaymentId !== '' && $paymentId !== '' && $settledPaymentId !== $paymentId) {
            $this->holdDuplicatePayment($order, $checkoutFormResult, $settledPaymentId);

            return false;
        }

        if ($this->isPaymentProcessed($order, $paymentId)) {
            return false;
        }

        // Paid through another gateway, or marked paid with another transaction ID, while this
        // payment's result was unknown: it is a second charge, never the order's payment.
        if ($this->isPaidOtherwise($order, $paymentId)) {
            $this->reportPaymentOnOrderPaidOtherwise($order, $checkoutFormResult);

            return false;
        }

        if ($order->get_date_paid() && $this->isLegacyInstallmentOrder($order)) {
            // Settled by 3.5.x (fee line booked, no processed marker; its token row holds the paid
            // amount): recorded so replays stay idempotent, but not reconciled or noted again.
            $order->update_meta_data(self::PROCESSED_PAYMENT_META, $paymentId !== '' ? $paymentId : 'processed');

            return false;
        }

        $orderTotal = $this->getOrderTotalBeforeFee($order);
        $problems = $this->findSettlementProblems($order, $checkoutFormResult, $token, $orderTotal);

        // iyzico: ship only when fraudStatus is 1 (approved); 0 is in review, -1 rejected. Absent means approved.
        $fraudStatus = method_exists($checkoutFormResult, 'getFraudStatus') ? $checkoutFormResult->getFraudStatus() : null;
        $isRejected = is_numeric($fraudStatus) && (int) $fraudStatus < 0;

        // Set even when held, so refunds made from WooCommerce reach the payment: never for a payment
        // iyzico rejected, and a held payment leaves it on a payment iyzico still reviews, which
        // stays the order's payment if the merchant completes the order (getAppliedPaymentId()).
        if ($paymentId !== '' && !$isRejected
            && (empty($problems) || empty(array_diff($this->getInReviewPaymentIds($order), [$paymentId])))) {
            $order->set_transaction_id($paymentId);
        }

        if (!empty($problems)) {
            $this->holdUnmatchedPayment($order, $paymentId, $problems);

            return true;
        }

        // Another payment's fee line still on the order (one in fraud review, or one WooCommerce could
        // not complete the order with): that payment is not applied, see getOrderTotalBeforeFee().
        $feePaymentId = (string) $order->get_meta(self::INSTALLMENT_PAYMENT_META);
        $otherFeePaymentId = ($feePaymentId !== '' && $feePaymentId !== $paymentId) ? $feePaymentId : '';

        if (is_numeric($fraudStatus) && (int) $fraudStatus <= 0) {
            // A payment in review matched the order, and nothing retrieves it again once iyzico
            // decides: its commission is booked now (replacing the line of an earlier payment in
            // review), so the order total and the WooCommerce refund limit are right when the
            // merchant completes the order. A rejected payment books nothing, and the line booked
            // while it was in review is removed.
            if ((int) $fraudStatus === 0) {
                if ($otherFeePaymentId !== '') {
                    $this->removeInstallmentFee($order, $otherFeePaymentId);
                }

                $this->checkInstallment($checkoutFormResult, $order, $orderTotal);
            } elseif ($paymentId !== '' && $feePaymentId === $paymentId) {
                $this->removeInstallmentFee($order, $paymentId);
            }

            $this->holdForFraudReview($order, $paymentId, (int) $fraudStatus);

            return true;
        }

        // Payments held, or reviewed for fraud, on this order before: none of them is applied.
        $heldPaymentIds = array_merge(
            $this->getHeldPaymentIds($order),
            array_map('strval', array_keys($this->getFraudReviewStates($order)))
        );

        // The order's total is this payment's from now on.
        if ($otherFeePaymentId !== '') {
            $this->removeInstallmentFee($order, $otherFeePaymentId);
            $heldPaymentIds[] = $otherFeePaymentId;
        }

        $heldPaymentIds = array_values(array_unique(array_diff($heldPaymentIds, ['processed', '', $paymentId])));

        // Booked (and saved) before the processed marker: a request that fails after this point
        // leaves the payment unprocessed, and its replay compares the total without this fee.
        $this->checkInstallment($checkoutFormResult, $order, $orderTotal);

        $order->update_meta_data(self::PROCESSED_PAYMENT_META, $paymentId !== '' ? $paymentId : 'processed');

        // The customer switched the order to another payment method (e.g. bank transfer on the
        // order-pay page) while this payment's result was not known: the iyzico payment pays it, so
        // the order gets its iyzico payment method back and refunds made from WooCommerce reach it.
        $previousPaymentMethod = (string) $order->get_payment_method();
        $previousPaymentMethodTitle = (string) $order->get_payment_method_title();
        $paymentMethodSwitched = !in_array($previousPaymentMethod, self::GATEWAY_IDS, true);

        if ($paymentMethodSwitched) {
            $this->restoreIyzicoPaymentMethod($order);
        }

        $statusBefore = $order->get_status();

        // Sets paid date, transaction ID and status, reduces stock, saves and fires woocommerce_payment_complete.
        $completed = $order->payment_complete($paymentId);

        if ($completed === false && !$order->is_paid() && !$order->get_date_paid()) {
            // WooCommerce caught an exception from a woocommerce_pre_payment_complete hook and left
            // the order unpaid. The payment stays unprocessed (its fee line stays booked), so the
            // re-check the caller queues, a webhook retry or a callback replay can still complete
            // it. The caller queues it: a re-check takes the next delay, so the checks stay bounded.
            // Nothing is noted yet: the attempt that completes the order adds the notes.
            $this->logger->warn('PaymentProcessor: payment_complete() failed for order '.$order->get_id().', payment '.$paymentId.'; left unprocessed.');
            $order->delete_meta_data(self::PROCESSED_PAYMENT_META);

            if ($paymentMethodSwitched) {
                $order->set_payment_method($previousPaymentMethod);
                $order->set_payment_method_title($previousPaymentMethodTitle);
            }

            $order->save();

            return null;
        }

        if ($note !== '') {
            $order->add_order_note($note, 0, true);
        }

        if ($paymentMethodSwitched && $previousPaymentMethod !== '') {
            $order->add_order_note('<strong>'.esc_html(sprintf(
                /* translators: 1: iyzico payment ID, 2: payment method the order had been switched to */
                __('iyzico payment %1$s paid this order, which had been switched to another payment method (%2$s). The payment method was set back to iyzico, so refunds made from WooCommerce go to payment %1$s. If the customer also pays with %2$s, refund one of the two payments.', 'iyzico-woocommerce'),
                $paymentId !== '' ? $paymentId : '-',
                $previousPaymentMethodTitle !== '' ? $previousPaymentMethodTitle : $previousPaymentMethod
            )).'</strong>', 0, true);
        }

        if (!empty($heldPaymentIds)) {
            $order->add_order_note('<strong>'.esc_html(sprintf(
                /* translators: 1: iyzico payment ID that paid the order, 2: comma-separated iyzico payment IDs held earlier on the order */
                __('iyzico payment %1$s paid this order. The iyzico payments held earlier on this order (%2$s) were not applied: refund them in the iyzico merchant panel unless that was already done. Refunds made from WooCommerce go to payment %1$s.', 'iyzico-woocommerce'),
                $paymentId !== '' ? $paymentId : '-',
                implode(', ', $heldPaymentIds)
            )).'</strong>', 0, true);

            // Reported now: their webhooks, re-checks and callback replays change nothing from here on.
            $reported = $order->get_meta(self::DUPLICATE_PAYMENTS_META);
            $reported = is_array($reported) ? array_map('strval', $reported) : [];
            $order->update_meta_data(
                self::DUPLICATE_PAYMENTS_META,
                array_values(array_unique(array_merge($reported, array_diff($heldPaymentIds, $this->getHeldPaymentIds($order)))))
            );
        }

        // payment_complete() does not save when the order is already in a paid status.
        $order->save();

        // The override belongs to the transition; an order completed by hand is never moved back.
        if ($order->get_status() !== $statusBefore) {
            $this->applyStatusOverride($order);
        }

        return true;
    }

    /**
     * H1: the payment must be for this order, in its currency and for the amount the payment form
     * was created with (the token row's initialize total), and that amount must still be the order
     * total. A response signature, when iyzico sends one, must match.
     *
     * A token row written by 3.5.x holds the order total as well, but 3.5.x sent the catalog basket
     * sum as price (before coupons, without tax on tax-exclusive stores): for those only the paid
     * amount is compared with it.
     *
     * @param float|null $orderTotal Order total without an installment fee line of this payment.
     *
     * @return string[] One entry per failed check, naming the field and both values.
     */
    private function findSettlementProblems(WC_Order $order, $checkoutFormResult, string $token, ?float $orderTotal): array
    {
        $problems = [];

        $orderId = (string) $order->get_id();
        $basketId = (string) $checkoutFormResult->getBasketId();

        if ($basketId !== $orderId) {
            $problems[] = sprintf(
                /* translators: 1: basket ID returned by iyzico, 2: WooCommerce order ID */
                __('basket ID %1$s in the iyzico result, %2$s expected', 'iyzico-woocommerce'),
                $basketId !== '' ? $basketId : '-',
                $orderId
            );
        }

        $currency = strtoupper((string) $checkoutFormResult->getCurrency());
        $orderCurrency = strtoupper((string) $order->get_currency());

        if ($currency !== $orderCurrency) {
            $problems[] = sprintf(
                /* translators: 1: currency returned by iyzico, 2: order currency */
                __('currency %1$s in the iyzico result, %2$s on the order', 'iyzico-woocommerce'),
                $currency !== '' ? $currency : '-',
                $orderCurrency
            );
        }

        $price = $this->toMinorUnits($checkoutFormResult->getPrice());
        $paidPrice = $this->toMinorUnits($checkoutFormResult->getPaidPrice());
        $currentTotal = $this->toMinorUnits($orderTotal !== null ? $orderTotal : $order->get_total());
        $row = $this->databaseManager->findOrderByToken($token);
        $reference = is_array($row) ? $this->toMinorUnits($row['total_amount'] ?? null) : null;

        if ($reference === null || $reference <= 0) {
            // Rows written before the initialize total was kept per token: compare with the order.
            $this->logger->warn('PaymentProcessor: no initialize amount on the token row of order '.$orderId.'; price checked against the order total.');
            $reference = $currentTotal;
        } elseif ($reference !== $currentTotal) {
            $problems[] = sprintf(
                /* translators: 1: order total when the payment form was created, 2: current order total */
                __('order total %1$s when the payment form was created, %2$s now', 'iyzico-woocommerce'),
                $this->formatMinorUnits($reference),
                $this->formatMinorUnits($currentTotal)
            );
        }

        if (is_array($row) && $this->databaseManager->isLegacyRow($row)) {
            if ($paidPrice === null || $paidPrice < $reference) {
                $problems[] = sprintf(
                    /* translators: 1: paid amount returned by iyzico, 2: order total when the payment form was created */
                    __('paid amount %1$s in the iyzico result is less than the order total %2$s', 'iyzico-woocommerce'),
                    $this->formatMinorUnits($paidPrice),
                    $this->formatMinorUnits($reference)
                );
            }
        } else {
            if ($price === null || $price !== $reference) {
                $problems[] = sprintf(
                    /* translators: 1: price returned by iyzico, 2: expected price */
                    __('price %1$s in the iyzico result, %2$s expected', 'iyzico-woocommerce'),
                    $this->formatMinorUnits($price),
                    $this->formatMinorUnits($reference)
                );
            }

            if ($paidPrice === null || ($price !== null && $paidPrice < $price)) {
                $problems[] = sprintf(
                    /* translators: 1: paid amount returned by iyzico, 2: price returned by iyzico */
                    __('paid amount %1$s in the iyzico result is less than the price %2$s', 'iyzico-woocommerce'),
                    $this->formatMinorUnits($paidPrice),
                    $this->formatMinorUnits($price)
                );
            }
        }

        if (!$this->checkResponseSignature($order, $checkoutFormResult, $token)) {
            $problems[] = __('the iyzico response signature does not match, so the result could not be authenticated', 'iyzico-woocommerce');
        }

        return $problems;
    }

    /**
     * @return bool false only when a signature is present, does not match and is enforced.
     */
    private function checkResponseSignature(WC_Order $order, $checkoutFormResult, string $token): bool
    {
        $verified = $this->signatureChecker->verifyCheckoutFormResult(
            $checkoutFormResult,
            (string) $this->checkoutSettings->findByKey('secret_key'),
            $token
        );

        if ($verified === null) {
            // iyzico does not document the signature as always present, so its absence is only logged.
            $this->logger->warn('PaymentProcessor: iyzico result for order '.$order->get_id().' carries no signature; not verified.');

            return true;
        }

        if ($verified) {
            return true;
        }

        $this->logger->error('PaymentProcessor: response signature mismatch for order '.$order->get_id().', payment '.(string) $checkoutFormResult->getPaymentId());

        /**
         * Filters whether a response signature mismatch keeps the order from being marked paid.
         * Returning false only logs the mismatch and adds a private note.
         *
         * @param bool     $enforce
         * @param WC_Order $order
         */
        if (apply_filters('iyzico_enforce_response_signature', true, $order)) {
            return false;
        }

        $order->add_order_note(__(
            'The iyzico response signature did not match. The payment was applied because signature enforcement is turned off; check the payment in the iyzico merchant panel.',
            'iyzico-woocommerce'
        ), 0, true);

        return true;
    }

    /**
     * The payment is recorded as held, not as the order's processed payment: an unpaid order goes
     * on hold, an order already paid by other means keeps its status. Either way the merchant gets
     * the note, and a later payment that matches the order still completes it.
     */
    private function holdUnmatchedPayment(WC_Order $order, string $paymentId, array $problems): void
    {
        $this->logger->warn(sprintf(
            'PaymentProcessor: payment %s not applied to order %d: %s',
            $paymentId,
            $order->get_id(),
            implode('; ', $problems)
        ));

        $heldPaymentIds = $this->getHeldPaymentIds($order);
        $heldPaymentIds[] = $paymentId !== '' ? $paymentId : 'processed';
        $order->update_meta_data(self::HELD_PAYMENTS_META, array_values(array_unique($heldPaymentIds)));

        $order->add_order_note('<strong>'.esc_html(sprintf(
            /* translators: 1: iyzico payment ID, 2: list of mismatches */
            __('iyzico payment %1$s was recorded but does not match this order: %2$s. The order was not marked as paid. Check the payment in the iyzico merchant panel, then complete the order or refund the payment.', 'iyzico-woocommerce'),
            $paymentId !== '' ? $paymentId : '-',
            implode('; ', $problems)
        )).'</strong>', 0, true);

        if (!$order->is_paid() && !$order->get_date_paid()) {
            $order->update_status('on-hold');

            return;
        }

        $order->save();
    }

    /**
     * iyzico still reviews the payment for fraud (0) or rejected it (-1). The order is not marked
     * paid and the payment is not recorded as processed, so a later retrieve that finds it approved
     * (webhook or callback replay) completes the order normally; usually the merchant completes or
     * cancels it by hand. Each payment's review state is noted once, and a second payment on the
     * order never replaces the state of the first.
     */
    private function holdForFraudReview(WC_Order $order, string $paymentId, int $fraudStatus): void
    {
        $states = $this->getFraudReviewStates($order);

        if (array_key_exists($paymentId, $states) && $states[$paymentId] === $fraudStatus) {
            $order->save();

            return;
        }

        $this->logger->warn(sprintf(
            'PaymentProcessor: payment %s on order %d has iyzico fraud status %d; order not marked as paid.',
            $paymentId,
            $order->get_id(),
            $fraudStatus
        ));

        $states[$paymentId] = $fraudStatus;
        $reviewKeys = [];

        foreach ($states as $reviewedPaymentId => $status) {
            $reviewKeys[] = $reviewedPaymentId.':'.$status;
        }

        $order->update_meta_data(self::FRAUD_REVIEW_META, $reviewKeys);

        // Refunds made from WooCommerce no longer go to a payment iyzico rejected.
        if ($fraudStatus < 0 && $paymentId !== '' && (string) $order->get_transaction_id() === $paymentId) {
            $order->set_transaction_id($this->getReviewedOrHeldPaymentId($order));
        }

        $inReviewPaymentIds = $this->getInReviewPaymentIds($order);

        if ($fraudStatus < 0 && !empty($inReviewPaymentIds)) {
            $message = sprintf(
                /* translators: 1: iyzico payment ID iyzico rejected, 2: comma-separated iyzico payment IDs still under review */
                __('iyzico rejected payment %1$s in its fraud review; it was not applied to this order. iyzico still reviews payment %2$s on this order: do not ship the order until iyzico approves that payment.', 'iyzico-woocommerce'),
                $paymentId !== '' ? $paymentId : '-',
                implode(', ', $inReviewPaymentIds)
            );
        } elseif ($fraudStatus < 0) {
            $message = sprintf(
                /* translators: %s: iyzico payment ID */
                __('iyzico rejected payment %s in its fraud review. The order was not marked as paid and must not be shipped. Check the payment under Suspicious Transactions in the iyzico merchant panel, then cancel the order.', 'iyzico-woocommerce'),
                $paymentId !== '' ? $paymentId : '-'
            );
        } else {
            $message = sprintf(
                /* translators: %s: iyzico payment ID */
                __('iyzico payment %s is under fraud review by iyzico. The order was not marked as paid; do not ship it until iyzico approves the payment. Check the payment under Suspicious Transactions in the iyzico merchant panel, then complete or cancel the order.', 'iyzico-woocommerce'),
                $paymentId !== '' ? $paymentId : '-'
            );
        }

        $order->add_order_note('<strong>'.esc_html($message).'</strong>', 0, true);

        if (!$order->is_paid() && !$order->get_date_paid()) {
            $order->update_status('on-hold');

            return;
        }

        $order->save();
    }

    /**
     * @return string[]
     */
    private function getHeldPaymentIds(WC_Order $order): array
    {
        $heldPaymentIds = $order->get_meta(self::HELD_PAYMENTS_META);

        return is_array($heldPaymentIds) ? array_map('strval', $heldPaymentIds) : [];
    }

    /**
     * The iyzico payment the order is settled with: the processed payment, or, when the merchant
     * has since marked the order paid, getReviewedOrHeldPaymentId(). '' when there is none. The
     * paid date counts as well as the status, so a duplicate report that put the order back on
     * hold does not undo the merchant's choice.
     */
    private function getAppliedPaymentId(WC_Order $order): string
    {
        $processedPaymentId = (string) $order->get_meta(self::PROCESSED_PAYMENT_META);

        if ($processedPaymentId !== '' || (!$order->is_paid() && !$order->get_date_paid())) {
            return $processedPaymentId;
        }

        return $this->getReviewedOrHeldPaymentId($order);
    }

    /**
     * The payment an order no payment completed is paid with once the merchant marks it paid: one
     * iyzico still reviews for fraud (the order's transaction ID, to which refunds made from
     * WooCommerce go, when it is one of them, else the latest), else the latest held one. '' when
     * there is none.
     */
    private function getReviewedOrHeldPaymentId(WC_Order $order): string
    {
        $inReviewPaymentIds = $this->getInReviewPaymentIds($order);

        if (!empty($inReviewPaymentIds)) {
            $transactionId = (string) $order->get_transaction_id();

            return in_array($transactionId, $inReviewPaymentIds, true) ? $transactionId : (string) end($inReviewPaymentIds);
        }

        $heldPaymentIds = array_diff($this->getHeldPaymentIds($order), ['processed']);

        return empty($heldPaymentIds) ? '' : (string) end($heldPaymentIds);
    }

    /**
     * Fraud review state of each payment noted in FRAUD_REVIEW_META, in the order the payments were
     * first noted: payment ID => fraud status (0 in review, -1 rejected). Numeric payment IDs come
     * back as integer keys. Also reads a single "<payment ID>:<fraud status>" string.
     *
     * @return array<int|string, int>
     */
    private function getFraudReviewStates(WC_Order $order): array
    {
        $stored = $order->get_meta(self::FRAUD_REVIEW_META);
        $states = [];

        foreach (is_array($stored) ? $stored : [$stored] as $reviewKey) {
            if (!is_scalar($reviewKey)) {
                continue;
            }

            $reviewKey = (string) $reviewKey;
            $separator = strrpos($reviewKey, ':');

            if ($separator !== false) {
                $states[substr($reviewKey, 0, $separator)] = (int) substr($reviewKey, $separator + 1);
            }
        }

        return $states;
    }

    /**
     * @return string[] Payments iyzico still reviews for fraud on this order, oldest first.
     */
    private function getInReviewPaymentIds(WC_Order $order): array
    {
        $inReviewPaymentIds = [];

        foreach ($this->getFraudReviewStates($order) as $reviewedPaymentId => $status) {
            if ($status === 0 && (string) $reviewedPaymentId !== '') {
                $inReviewPaymentIds[] = (string) $reviewedPaymentId;
            }
        }

        return $inReviewPaymentIds;
    }

    /**
     * The order total without an iyzico installment fee line, if one is booked: this payment's own
     * (the fee is booked just before the payment is marked processed, so a request that failed in
     * between leaves it on an order its replay still has to reconcile), or that of a payment that
     * is not applied (in fraud review, or left unprocessed), which no payment form was created with.
     * completePayment() calls this only when the order has no processed payment, so a fee line
     * recorded here never belongs to the order's applied payment. The line on the order counts, not
     * the fee recorded with it: the merchant may have removed it (e.g. that of a payment iyzico
     * rejected in its panel) or changed it.
     */
    private function getOrderTotalBeforeFee(WC_Order $order): float
    {
        $total = (float) $order->get_total();
        $feePaymentId = (string) $order->get_meta(self::INSTALLMENT_PAYMENT_META);

        if ($feePaymentId === '') {
            return $total;
        }

        foreach ($order->get_fees() as $item) {
            if ((string) $item->get_meta(self::FEE_ITEM_PAYMENT_META) === $feePaymentId) {
                $total -= (float) $item->get_total();
            }
        }

        return $total;
    }

    private function isHeldPayment(WC_Order $order, string $paymentId): bool
    {
        return in_array($paymentId !== '' ? $paymentId : 'processed', $this->getHeldPaymentIds($order), true);
    }

    private function isReportedDuplicate(WC_Order $order, string $paymentId): bool
    {
        $reported = $order->get_meta(self::DUPLICATE_PAYMENTS_META);

        return $paymentId !== '' && is_array($reported) && in_array($paymentId, array_map('strval', $reported), true);
    }

    private function isHeldOrInReview(WC_Order $order, string $paymentId): bool
    {
        if ($this->isHeldPayment($order, $paymentId)) {
            return true;
        }

        return $paymentId !== '' && array_key_exists($paymentId, $this->getFraudReviewStates($order));
    }

    /**
     * M4: a different payment on an order iyzico already settled means the customer was probably
     * charged twice. The settled payment keeps the order's transaction ID and meta (WooCommerce
     * refunds go to it); the new one stays on its own token row and is reported once.
     */
    private function holdDuplicatePayment(WC_Order $order, $checkoutFormResult, string $settledPaymentId): void
    {
        $paymentId = (string) $checkoutFormResult->getPaymentId();
        $reported = $order->get_meta(self::DUPLICATE_PAYMENTS_META);
        $reported = is_array($reported) ? $reported : [];

        if (in_array($paymentId, $reported, true)) {
            return;
        }

        $this->logger->warn('PaymentProcessor: duplicate payment '.$paymentId.' on order '.$order->get_id().', already paid with '.$settledPaymentId);

        $reported[] = $paymentId;
        $order->update_meta_data(self::DUPLICATE_PAYMENTS_META, $reported);

        $order->add_order_note('<strong>'.esc_html(sprintf(
            /* translators: 1: new iyzico payment ID, 2: paid amount, 3: currency, 4: iyzico payment ID the order is settled with */
            __('Duplicate payment: iyzico payment %1$s (%2$s %3$s) was received for this order, which was already paid with iyzico payment %4$s. The customer may have been charged twice. Refund payment %1$s in the iyzico merchant panel; refunds made from WooCommerce go to payment %4$s.', 'iyzico-woocommerce'),
            $paymentId,
            $this->formatMinorUnits($this->toMinorUnits($checkoutFormResult->getPaidPrice())),
            (string) $checkoutFormResult->getCurrency(),
            $settledPaymentId
        )).'</strong>', 0, true);

        $order->update_status('on-hold');
    }

    /**
     * The order is paid without an iyzico payment applied to it: through another gateway, or marked
     * paid by the merchant with another transaction ID. An iyzico payment arriving now (a re-check
     * or webhook for a callback that could not be confirmed) is then a second charge. An order the
     * merchant marked paid while it still has iyzico as payment method, without another transaction
     * ID, is not: the payment the merchant confirmed is applied to it.
     */
    private function isPaidOtherwise(WC_Order $order, string $paymentId): bool
    {
        if ((!$order->is_paid() && !$order->get_date_paid()) || $this->getAppliedPaymentId($order) !== '') {
            return false;
        }

        if (!in_array($order->get_payment_method(), self::GATEWAY_IDS, true)) {
            return true;
        }

        $transactionId = (string) $order->get_transaction_id();

        return $transactionId !== '' && $paymentId !== '' && $transactionId !== $paymentId;
    }

    /**
     * The iyzico gateway handles the refunds of both iyzico gateways (Checkout Form and Pay with
     * iyzico), so it becomes the payment method of an order an iyzico payment paid after the
     * customer had switched it to another method.
     */
    private function restoreIyzicoPaymentMethod(WC_Order $order): void
    {
        $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];

        if (isset($gateways['iyzico']) && is_object($gateways['iyzico'])) {
            // Sets the gateway's ID and title.
            $order->set_payment_method($gateways['iyzico']);

            return;
        }

        $order->set_payment_method('iyzico');
        $order->set_payment_method_title('iyzico');
    }

    /**
     * Like a duplicate payment (holdDuplicatePayment()), reported once and never applied: the order
     * keeps its payment method, transaction ID, total and status, as an order paid by other means
     * does when a payment does not match it (holdUnmatchedPayment()).
     */
    private function reportPaymentOnOrderPaidOtherwise(WC_Order $order, $checkoutFormResult): void
    {
        $paymentId = (string) $checkoutFormResult->getPaymentId();
        $transactionId = (string) $order->get_transaction_id();
        $paymentMethod = (string) $order->get_payment_method_title();

        if ($paymentMethod === '') {
            $paymentMethod = (string) $order->get_payment_method();
        }

        $this->logger->warn('PaymentProcessor: payment '.$paymentId.' on order '.$order->get_id().', already paid by other means ('.$order->get_payment_method().', transaction '.$transactionId.'); not applied.');

        if ($paymentId !== '') {
            $reported = $order->get_meta(self::DUPLICATE_PAYMENTS_META);
            $reported = is_array($reported) ? $reported : [];
            $reported[] = $paymentId;
            $order->update_meta_data(self::DUPLICATE_PAYMENTS_META, array_values(array_unique(array_map('strval', $reported))));
        }

        $order->add_order_note('<strong>'.esc_html(sprintf(
            /* translators: 1: iyzico payment ID, 2: paid amount, 3: currency, 4: payment method of the order, 5: transaction ID of the order */
            __('Duplicate payment: iyzico payment %1$s (%2$s %3$s) was received for this order, which was already paid by other means (payment method: %4$s, transaction ID: %5$s). The customer may have been charged twice. The iyzico payment was not applied to the order: unless the order was paid with it, refund it in the iyzico merchant panel.', 'iyzico-woocommerce'),
            $paymentId !== '' ? $paymentId : '-',
            $this->formatMinorUnits($this->toMinorUnits($checkoutFormResult->getPaidPrice())),
            (string) $checkoutFormResult->getCurrency(),
            $paymentMethod !== '' ? $paymentMethod : '-',
            $transactionId !== '' ? $transactionId : '-'
        )).'</strong>', 0, true);

        $order->save();
    }

    /**
     * Amounts are compared in minor units, so float noise (19.989999...) never decides a match.
     * Rounded to 2 decimals first, as the initialize amount is (number_format), so a store with
     * 3 price decimals compares 128.015 as 128.02 on every PHP version.
     */
    private function toMinorUnits($amount): ?int
    {
        if (!is_numeric($amount)) {
            return null;
        }

        return (int) round(round((float) $amount, 2) * 100);
    }

    private function formatMinorUnits(?int $amount): string
    {
        return $amount === null ? '-' : number_format($amount / 100, 2, '.', '');
    }

    private function isPaymentProcessed(WC_Order $order, $paymentId): bool
    {
        $processed = (string) $order->get_meta(self::PROCESSED_PAYMENT_META);

        if ($processed === '') {
            return false;
        }

        return (string) $paymentId === '' || $processed === (string) $paymentId;
    }

    private function isSettled(WC_Order $order): bool
    {
        if ((string) $order->get_meta(self::PROCESSED_PAYMENT_META) !== '' || $order->is_paid()) {
            return true;
        }

        // On hold for an iyzico payment the merchant has to review (mismatch, fraud review): money was
        // taken, so failure and pending results leave the order alone until the merchant moves it.
        return $order->has_status('on-hold')
            && (!empty($this->getHeldPaymentIds($order)) || !empty($this->getFraudReviewStates($order)));
    }

    /**
     * Failure and pending results (failed, on-hold) may only move an order that was never paid:
     * no settled iyzico payment, not in a paid status and no paid date (which also covers orders
     * paid before the processed marker existed, and paid orders put on-hold or refunded since).
     */
    private function canDemote(WC_Order $order): bool
    {
        return !$this->isSettled($order) && !$order->get_date_paid();
    }

    private function applyStatusOverride(WC_Order $order): void
    {
        $settingsOrderStatus = $this->checkoutSettings->findByKey('order_status');

        if (!in_array($settingsOrderStatus, self::ALLOWED_STATUS_OVERRIDES, true)) {
            return;
        }

        if (!$order->has_status($settingsOrderStatus)) {
            $order->update_status($settingsOrderStatus);
        }
    }

    /**
     * Per-order mutex based on a unique row in the options table (INSERT IGNORE is atomic).
     * The row holds "<time>:<owner>", so only the holder can release it and a stale lock is
     * taken over by exactly one waiter (compare-and-swap on the value it observed).
     */
    private function acquireLock(int $orderId, int $waitSeconds = 0): bool
    {
        global $wpdb;

        $lockName = 'iyzico_lock_'.$orderId;
        $deadline = time() + $waitSeconds;

        do {
            $lockValue = time().':'.wp_generate_password(20, false);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $lockName,
                $lockValue
            ));

            if ($inserted) {
                $this->lockValues[$orderId] = $lockValue;

                return true;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $lockedValue = $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                $lockName
            ));

            // The leading timestamp also reads locks written by older versions (time only).
            if ($lockedValue !== null && (time() - (int) $lockedValue) > self::LOCK_TTL) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $stolen = $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                    $lockValue,
                    $lockName,
                    (string) $lockedValue
                ));

                if ((int) $stolen === 1) {
                    $this->lockValues[$orderId] = $lockValue;
                    $this->logger->warn('PaymentProcessor: stale lock on order '.$orderId.' taken over.');

                    return true;
                }
            }

            if (time() >= $deadline) {
                return false;
            }

            usleep(250000);
        } while (true);
    }

    private function releaseLock(int $orderId): void
    {
        global $wpdb;

        if (!isset($this->lockValues[$orderId])) {
            return;
        }

        // Deletes only this request's lock, never one a waiter took over after it went stale.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(
            $wpdb->options,
            ['option_name' => 'iyzico_lock_'.$orderId, 'option_value' => $this->lockValues[$orderId]],
            ['%s', '%s']
        );

        unset($this->lockValues[$orderId]);
    }

    /**
     * @param bool $unconfirmed The payment result is not known yet. WooCommerce prints no session
     *                          notices on the order-received page, so this is flagged on the order
     *                          for renderUnconfirmedNotice() instead.
     */
    private function redirectToOrderReceived(WC_Order $order, bool $unconfirmed = false): void
    {
        if ($unconfirmed) {
            set_transient(self::UNCONFIRMED_TRANSIENT.$order->get_id(), 1, HOUR_IN_SECONDS);
        }

        wp_safe_redirect($order->get_checkout_order_received_url());
        exit;
    }

    /**
     * Thank-you page line (woocommerce_thankyou_iyzico / woocommerce_thankyou_pwi, which the
     * classic template and the order confirmation block both fire) for an order whose payment
     * result the callback could not confirm. Shown only while the order is still unsettled.
     *
     * @param int $orderId
     */
    public static function renderUnconfirmedNotice($orderId): void
    {
        $orderId = absint($orderId);

        if ($orderId <= 0 || get_transient(self::UNCONFIRMED_TRANSIENT.$orderId) === false) {
            return;
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order) {
            return;
        }

        // Settled, or on hold for the merchant, since the redirect: nothing left to confirm.
        if (!$order->has_status(['pending', 'failed']) || (string) $order->get_meta(self::PROCESSED_PAYMENT_META) !== '') {
            delete_transient(self::UNCONFIRMED_TRANSIENT.$orderId);

            return;
        }

        $message = __(
            'We are still confirming your payment with iyzico. Your order will be updated as soon as iyzico confirms it; please contact us before trying to pay again.',
            'iyzico-woocommerce'
        );

        if (function_exists('wc_print_notice')) {
            wc_print_notice(esc_html($message), 'notice');

            return;
        }

        echo '<p class="woocommerce-info">'.esc_html($message).'</p>';
    }

    /**
     * Once the token matched an order, an error (often from another plugin's order hook) may come
     * after the payment was applied or while its result is unknown: the customer then gets the
     * order page, not a payment failure that invites a second payment. An order left unsettled is
     * asked about again later, like a callback without a verdict.
     *
     * @param string $token The callback token, '' when unknown.
     */
    private function handleException(Throwable $e, int $orderId = 0, string $token = ''): void
    {
        $isException = $e instanceof Exception;

        $this->logger->error('PaymentProcessor.php: '.($isException ? '' : get_class($e).': ').$e->getMessage());
        $order = null;

        if ($orderId > 0) {
            try {
                $order = $this->loadFreshOrder($orderId);
                $isSettled = $order ? $this->isSettled($order) : false;
            } catch (Throwable $loadError) {
                $this->logger->error('PaymentProcessor.php: order '.$orderId.' could not be reloaded: '.$loadError->getMessage());
                $order = null;
                $isSettled = false;
            }

            if ($order && (!$isException || $isSettled)) {
                if (!$isSettled) {
                    try {
                        $this->scheduleRecheck($orderId, $token, 0);
                    } catch (Throwable $scheduleError) {
                        $this->logger->error('PaymentProcessor.php: re-check of order '.$orderId.' could not be scheduled: '.$scheduleError->getMessage());
                    }
                }

                $this->redirectToOrderReceived($order, !$isSettled);
            }
        }

        $message = $isException
            ? $e->getMessage()
            : __("An unknown error occurred during the payment process. Please try again.", "iyzico-woocommerce");

        // No wc_add_notice() here: PublicHooks turns the session message into the notice, once.
        $this->redirectToPaymentPage($message, $order);
    }

    /**
     * Webhook without signature: the payment result is re-read from iyzico before any change.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function processWebhook($response)
    {
        try {
            $token = $response['token'];
            $iyziOrder = $this->databaseManager->findOrderByToken($token);

            if (!is_array($iyziOrder)) {
                return $this->webhookError('order_not_found', 'Order not found for token.', 404);
            }

            return $this->settleWebhookFromRetrieve($iyziOrder, $token, strtoupper($response['iyziEventType']));
        } catch (Throwable $e) {
            return $this->webhookException($e);
        }
    }

    /**
     * Webhook with a verified X-IYZ-SIGNATURE-V3 header.
     *
     * The signature only proves the sender knows the secret key, so the
     * payment state is still re-read from iyzico before the order is
     * touched, exactly like the unsigned path.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function processWebhookWithSignature($response)
    {
        try {
            $token = $response['token'];
            $iyziOrder = $this->databaseManager->findOrderByToken($token);

            if (!is_array($iyziOrder)) {
                return $this->webhookError('order_not_found', 'Order not found for token.', 404);
            }

            return $this->settleWebhookFromRetrieve($iyziOrder, $token, strtoupper($response['iyziEventType']));
        } catch (Throwable $e) {
            return $this->webhookException($e);
        }
    }

    /**
     * Settles a webhook by re-reading the payment from iyzico, the only
     * state either webhook path trusts.
     *
     * @return WP_REST_Response|WP_Error
     */
    private function settleWebhookFromRetrieve(array $iyziOrder, string $token, string $iyziEventType)
    {
        $orderId = (int) $iyziOrder['order_id'];

        // Refund events never change the order (see applyWebhookEvent()): iyzico is not asked.
        if (strpos($iyziEventType, 'REFUND') !== false) {
            return $this->webhookAccepted('ignored');
        }

        // Like the callback, whoever knows a token cannot make the store call iyzico at will: a
        // payment already recorded on the order is not asked about again, and a token is
        // retrieved at most once per WEBHOOK_RETRIEVE_INTERVAL (iyzico retries a 5xx later).
        $order = $this->loadFreshOrder($orderId);

        if (!$order) {
            return $this->webhookError('order_not_found', 'Order not found.', 404);
        }

        if ($this->isRecordedPayment($order, (string) ($iyziOrder['payment_id'] ?? ''))) {
            return $this->webhookAccepted('processed');
        }

        $throttleKey = 'iyzico_webhook_'.md5($token);

        if (get_transient($throttleKey) !== false) {
            return new WP_Error('retrieve_throttled', 'Webhook for this token repeated too soon, retry later.', ['status' => 503]);
        }

        set_transient($throttleKey, time(), self::WEBHOOK_RETRIEVE_INTERVAL);

        $conversationId = (string) ($iyziOrder['conversation_id'] ?? '');
        $checkoutFormResult = $this->retrieveCheckoutForm($token, $conversationId);

        if ($checkoutFormResult === null || !$this->isPaymentVerdict($checkoutFormResult)) {
            // Covers transport failures (every field null) and iyzico's transient
            // "failure" envelopes without a payment result (system error, rate limit):
            // answering 5xx makes iyzico retry instead of treating the event as handled.
            // A verdict is read as the callback reads it, so a FAILURE paymentStatus is
            // final whichever envelope carries it.
            $this->logger->webhook(sprintf(
                'Retrieve for order %d not confirmed: status=%s paymentStatus=%s errorCode=%s%s',
                $orderId,
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getStatus() : '',
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getPaymentStatus() : '',
                $checkoutFormResult !== null ? (string) $checkoutFormResult->getErrorCode() : '',
                $this->transportError()
            ));

            return $this->webhookError('retrieve_failed', 'Payment state could not be confirmed with iyzico.', 503);
        }

        return $this->applyWebhookEvent($orderId, $token, $iyziEventType, $checkoutFormResult);
    }

    /**
     * The retrieved result decides, not the event type: iyzico documents more event types for
     * the Checkout Form and Pay with iyzico (e.g. CONTACTLESS_AUTH for a QR payment) than the
     * ones named here, and a 2xx answer stops its retries.
     *
     * @return WP_REST_Response|WP_Error
     */
    private function applyWebhookEvent(int $orderId, string $token, string $iyziEventType, $checkoutFormResult)
    {
        // A refund's retrieve still reports the refunded payment as SUCCESS; it must not complete
        // (or revive a cancelled) order.
        if (strpos($iyziEventType, 'REFUND') !== false) {
            return $this->webhookAccepted('ignored');
        }

        $successNotes = [
            'CHECKOUT_FORM_AUTH' => __("This payment was confirmed via webhook.", "iyzico-woocommerce"),
            'CREDIT_PAYMENT_AUTH' => __("The shopping loan transaction was completed successfully.", "iyzico-woocommerce"),
            'BANK_TRANSFER_AUTH' => __("The bank transfer transaction was completed successfully.", "iyzico-woocommerce"),
            'BALANCE' => __("The balance payment transaction was completed successfully.", "iyzico-woocommerce"),
            'BKM_AUTH' => __("The BKM Express transaction was completed successfully.", "iyzico-woocommerce"),
        ];

        $eventLabel = (string) preg_replace('/[^A-Z0-9_]/', '', $iyziEventType);

        if (isset($successNotes[$iyziEventType])) {
            $successNote = $successNotes[$iyziEventType];
        } elseif ($eventLabel !== '') {
            $successNote = sprintf(
                /* translators: %s: iyzico webhook event type, e.g. CONTACTLESS_AUTH */
                __('This payment was confirmed via iyzico webhook (%s).', 'iyzico-woocommerce'),
                $eventLabel
            );
        } else {
            $successNote = $successNotes['CHECKOUT_FORM_AUTH'];
        }

        $failureNote = $iyziEventType === 'CREDIT_PAYMENT_AUTH'
            ? __("The shopping loan transaction failed.", "iyzico-woocommerce")
            : null;

        $result = $this->applyRetrievedResult($orderId, $token, $checkoutFormResult, $successNote, $failureNote, false);

        if ($result === 'locked') {
            return $this->webhookError('order_locked', 'Order is being processed, retry later.', 409);
        }

        if ($result === 'not_found') {
            return $this->webhookError('order_not_found', 'Order not found.', 404);
        }

        if ($result === 'retry') {
            // WooCommerce could not complete the order: the re-checks queued here settle it.
            $this->scheduleRecheck($orderId, $token, 0);
        }

        return $this->webhookAccepted($result);
    }

    /**
     * Applies a retrieved payment verdict to the order, for the webhook and for the re-check of a
     * callback that could not confirm it. Nothing is written before the lock is held and the order
     * is known to exist, so a 'locked' or 'not_found' result leaves no trace.
     *
     * @param string      $successNote Order note when the payment completes the order ('' for none).
     * @param string|null $failureNote Order note when a FAILURE moves an unpaid order to failed;
     *                                 null leaves the order alone on a FAILURE.
     * @param bool        $isRecheck   A re-check answers an old callback: a FAILURE or pending result
     *                                 then only moves an order still waiting for this token's payment.
     *
     * @return string 'processed', 'ignored' (no final result yet), 'retry' (a SUCCESS WooCommerce
     *                could not complete the order with, left unprocessed), 'locked' or 'not_found'.
     */
    private function applyRetrievedResult(
        int $orderId,
        string $token,
        $checkoutFormResult,
        string $successNote,
        ?string $failureNote,
        bool $withPaymentNote,
        bool $isRecheck = false
    ): string {
        $paymentStatus = strtoupper((string) $checkoutFormResult->getPaymentStatus());

        $pendingNotes = [
            'INIT_BANK_TRANSFER' => __('iyzico Bank transfer/EFT payment is pending.', 'iyzico-woocommerce'),
            'INIT_CREDIT' => __("The shopping credit transaction has been initiated.", "iyzico-woocommerce"),
            'PENDING_CREDIT' => __("Currently in the process of applying for a shopping loan.", "iyzico-woocommerce"),
        ];

        if (!$this->acquireLock($orderId, self::WEBHOOK_LOCK_WAIT)) {
            return 'locked';
        }

        try {
            $order = $this->loadFreshOrder($orderId);

            if (!$order) {
                return 'not_found';
            }

            // A webhook-first settle records the payment ID too, or refunds would lack it.
            $previousPaymentStatus = $this->updateIyziOrder($token, $checkoutFormResult);

            if ($paymentStatus === 'SUCCESS') {
                // Card details are booked here too: the callback may never arrive.
                $this->enrichOrder($order, $checkoutFormResult, $withPaymentNote);

                $completed = $this->completePayment($order, $checkoutFormResult, $token, $successNote);

                if ($completed === false) {
                    // Already settled or held: keep the card details added above.
                    $order->save();
                }

                // null: WooCommerce could not complete the order, so the caller asks again later.
                return $completed === null ? 'retry' : 'processed';
            }

            // Money taken is always recorded above; an order paid, or being paid, by other means since
            // (another gateway, a newer iyzico form, a cancellation) is not moved by an older token's
            // failure or pending result, whether it arrives by webhook or by re-check.
            $mayDemote = $isRecheck ? $this->isAwaitingToken($order, $token) : $this->isCurrentAttempt($order, $token);

            if (isset($pendingNotes[$paymentStatus])) {
                // Noted once per pending state, although the callback, the webhook and their retries all report it.
                $alreadyNoted = $order->has_status('on-hold') && $previousPaymentStatus === $paymentStatus;

                if ($mayDemote && $this->canDemote($order) && !$alreadyNoted) {
                    $order->add_order_note($pendingNotes[$paymentStatus], 0, true);
                    $order->update_status('on-hold');
                }

                return 'processed';
            }

            if ($paymentStatus === 'FAILURE' && $failureNote !== null) {
                if ($mayDemote && $this->canDemote($order) && !$order->has_status('failed')) {
                    $order->add_order_note($failureNote, 0, true);
                    $order->update_status('failed');
                    delete_transient(self::UNCONFIRMED_TRANSIENT.$orderId);
                }

                return 'processed';
            }

            return 'ignored';
        } finally {
            $this->releaseLock($orderId);
        }
    }

    /**
     * Queues the next re-check of a callback token whose result is not known yet, and keeps the
     * order flagged as unconfirmed until then (see keepUnconfirmedOrder()). Nothing is queued once
     * every delay in RECHECK_DELAYS was used.
     */
    private function scheduleRecheck(int $orderId, string $token, int $attempt): void
    {
        if (!isset(self::RECHECK_DELAYS[$attempt]) || $token === '' || !function_exists('wp_schedule_single_event')) {
            return;
        }

        $delay = self::RECHECK_DELAYS[$attempt];
        $args = [$orderId, $token, $attempt];

        set_transient(self::UNCONFIRMED_TRANSIENT.$orderId, 1, $delay + HOUR_IN_SECONDS);

        if (wp_next_scheduled(self::RECHECK_HOOK, $args) === false) {
            wp_schedule_single_event(time() + $delay, self::RECHECK_HOOK, $args);
        }
    }

    /**
     * WP-Cron handler of RECHECK_HOOK: asks iyzico again for a callback token's result and settles
     * the order through the same locked path as the webhook (callback semantics on a FAILURE).
     *
     * @param int    $orderId
     * @param string $token
     * @param int    $attempt Index into RECHECK_DELAYS of this re-check.
     */
    public static function recheckPayment($orderId, $token, $attempt = 0): void
    {
        (new self())->runRecheck((int) $orderId, (string) $token, (int) $attempt);
    }

    private function runRecheck(int $orderId, string $token, int $attempt): void
    {
        try {
            $iyziOrder = $this->databaseManager->findOrderByToken($token);

            if (!is_array($iyziOrder) || (int) $iyziOrder['order_id'] !== $orderId) {
                return;
            }

            $order = $this->loadFreshOrder($orderId);

            // Nothing is left to ask once the token's own payment is recorded on the order, and a
            // trashed order is left alone. An order settled otherwise (another payment, another
            // gateway, or marked paid by the merchant) is still asked about: a second charge is then
            // reported, and the payment the merchant confirmed (iyzico still the payment method, no
            // other transaction ID) gets its payment ID, fee line and card details.
            if (!$order || $order->has_status('trash') || $this->isRecordedPayment($order, (string) ($iyziOrder['payment_id'] ?? ''))) {
                return;
            }

            $checkoutFormResult = $this->retrieveCheckoutForm($token, (string) ($iyziOrder['conversation_id'] ?? ''));

            if ($checkoutFormResult === null || !$this->isPaymentVerdict($checkoutFormResult)) {
                $this->logger->warn(sprintf(
                    'PaymentProcessor: re-check %d of order %d: payment result still not confirmed by iyzico: status=%s errorCode=%s%s',
                    $attempt + 1,
                    $orderId,
                    $checkoutFormResult !== null ? (string) $checkoutFormResult->getStatus() : '',
                    $checkoutFormResult !== null ? (string) $checkoutFormResult->getErrorCode() : '',
                    $this->transportError()
                ));
                $this->scheduleRecheck($orderId, $token, $attempt + 1);

                return;
            }

            $this->logCheckoutFormResult($orderId, $checkoutFormResult);

            // Also on an order the merchant marked paid meanwhile, where no payment note is added.
            $successNote = sprintf(
                /* translators: %s: iyzico payment ID */
                __('iyzico payment %s was confirmed by a later check with iyzico.', 'iyzico-woocommerce'),
                (string) $checkoutFormResult->getPaymentId()
            );

            $result = $this->applyRetrievedResult(
                $orderId,
                $token,
                $checkoutFormResult,
                $successNote,
                $this->getFailureMessage($checkoutFormResult),
                true,
                true
            );

            if ($result === 'processed') {
                delete_transient(self::UNCONFIRMED_TRANSIENT.$orderId);

                return;
            }

            // Locked by another request, no final result yet (e.g. 3-D Secure still open), or
            // WooCommerce could not complete the order ('retry'): the next delay, never attempt 0
            // again, so the re-checks stay bounded and the order stays flagged as unconfirmed.
            if ($result !== 'not_found') {
                $this->scheduleRecheck($orderId, $token, $attempt + 1);
            }
        } catch (Throwable $e) {
            // Including an error from another plugin's order hook after the payment was applied: a
            // later re-check then finds the order settled and changes nothing.
            $this->logger->error('PaymentProcessor: re-check of order '.$orderId.' failed: '.$e->getMessage());

            try {
                $this->scheduleRecheck($orderId, $token, $attempt + 1);
            } catch (Throwable $scheduleError) {
                $this->logger->error('PaymentProcessor: next re-check of order '.$orderId.' could not be scheduled: '.$scheduleError->getMessage());
            }
        }
    }

    /**
     * The token is the order's current iyzico attempt: the order still uses an iyzico payment
     * method, is still before payment (pending or failed, or on-hold from that attempt's pending
     * bank transfer or shopping credit) and no later iyzico payment form was opened for it.
     * Cancelled, refunded and other-gateway orders are never moved by a payment result.
     */
    private function isCurrentAttempt(WC_Order $order, string $token): bool
    {
        if (!in_array($order->get_payment_method(), self::GATEWAY_IDS, true) || !$order->has_status(['pending', 'failed', 'on-hold'])) {
            return false;
        }

        $latestRow = $this->databaseManager->findOrderByOrderId($order->get_id());

        return is_array($latestRow) && hash_equals((string) ($latestRow['token'] ?? ''), $token);
    }

    /**
     * The order still waits for this token's payment: unpaid, still with an iyzico payment method,
     * and no later iyzico payment form was opened for it.
     */
    private function isAwaitingToken(WC_Order $order, string $token): bool
    {
        if (!in_array($order->get_payment_method(), self::GATEWAY_IDS, true) || !$order->has_status(['pending', 'failed'])) {
            return false;
        }

        $latestRow = $this->databaseManager->findOrderByOrderId($order->get_id());

        return is_array($latestRow) && hash_equals((string) ($latestRow['token'] ?? ''), $token);
    }

    /**
     * woocommerce_cancel_unpaid_order filter: an iyzico order whose payment result is still being
     * confirmed is not cancelled for being unpaid, since the customer may have been charged.
     *
     * @param bool     $cancel
     * @param WC_Order $order
     *
     * @return bool
     */
    public static function keepUnconfirmedOrder($cancel, $order)
    {
        if (!$cancel || !$order instanceof WC_Order || !in_array($order->get_payment_method(), self::GATEWAY_IDS, true)) {
            return $cancel;
        }

        return get_transient(self::UNCONFIRMED_TRANSIENT.$order->get_id()) === false ? $cancel : false;
    }

    private function webhookAccepted(string $result): WP_REST_Response
    {
        return new WP_REST_Response(['result' => $result], 200);
    }

    private function webhookError(string $code, string $message, int $status): WP_Error
    {
        $this->logger->webhook("Error ($status): $message");

        return new WP_Error($code, $message, ['status' => $status]);
    }

    /**
     * Unexpected errors only: a missing order is answered with 404 where it is detected.
     */
    private function webhookException(Throwable $e): WP_Error
    {
        $this->logger->error('PaymentProcessor webhook: '.$e->getMessage());

        return new WP_Error('webhook_processing_failed', 'Webhook could not be processed.', ['status' => 500]);
    }
}
