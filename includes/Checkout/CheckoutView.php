<?php

namespace Iyzico\IyzipayWoocommerce\Checkout;

defined('ABSPATH') || exit;

use Iyzipay\Model\CheckoutFormInitialize;

class CheckoutView
{
    private const LOADING_ID = 'loadingBar';
    private const INFO_BOX_ID = 'infoBox';
    private const CHECKOUT_FORM_ID = 'iyzipay-checkout-form';

    public const IFRAME_LOADED_ACTION = 'iyzico_iframe_loaded';

    private CheckoutSettings $checkoutSettings;

    private int $orderId = 0;

    private string $orderKey = '';

    public function __construct()
    {
        $this->checkoutSettings = new CheckoutSettings();
    }

    /**
     * The order the form is for: its ID and key go with the "form loaded" notice, so only the
     * customer holding this order's key can add that note.
     */
    public function setOrder(int $orderId, string $orderKey): void
    {
        $this->orderId = $orderId;
        $this->orderKey = $orderKey;
    }

    public function renderCheckoutForm(CheckoutFormInitialize $checkoutFormInitialize): void
    {
        if ($checkoutFormInitialize->getStatus() === 'success') {
            $this->renderInfoBox();

            $className = $this->checkoutSettings->findByKey('form_class') ?? 'popup';

            $allowed_html = [
                'div' => ['id' => [], 'class' => [], 'style' => []],
                'script' => ['type' => [], 'src' => []],
                'style' => [],
                'p' => ['class' => []],
                'strong' => [],
            ];

            printf(
                '<div id="%s" class="%s" style="display:none">%s</div>',
                esc_attr(self::CHECKOUT_FORM_ID),
                esc_attr($className),
                wp_kses($checkoutFormInitialize->getCheckoutFormContent(), $allowed_html)
            );

            $this->renderUiControlScript();
        } else {
            // A transport failure has no error message; never leave the receipt page blank.
            $errorMessage = $checkoutFormInitialize->getErrorMessage();
            echo esc_html($errorMessage ?: __(
                'An unknown error occurred during the payment process. Please try again.',
                'iyzico-woocommerce'
            ));
        }
    }

    /**
     * @return void
     */
    private function renderInfoBox(): void
    {
        $paymentValue = $this->checkoutSettings->findByKey('payment_checkout_value');
        printf(
            '<p id="%s" style="display:none">%s</p>',
            esc_attr(self::INFO_BOX_ID),
            esc_html($paymentValue)
        );
    }

    /**
     * @return void
     */
    private function renderUiControlScript(): void
    {
        ?>
        <script type="text/javascript">
            var iyzicoNotifyIframeLoaded = function () {
                var orderId = <?php echo (int) $this->orderId; ?>;
                var orderKey = '<?php echo esc_js($this->orderKey); ?>';
                if (!orderId || !orderKey || window.iyzicoIframeLoadedNotified) {
                    return;
                }
                window.iyzicoIframeLoadedNotified = true;
                try {
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', '<?php echo esc_url(admin_url('admin-ajax.php')); ?>', true);
                    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
                    xhr.send('action=<?php echo esc_js(self::IFRAME_LOADED_ACTION); ?>'
                        + '&order_id=' + encodeURIComponent(orderId)
                        + '&order_key=' + encodeURIComponent(orderKey)
                        + '&nonce=' + encodeURIComponent('<?php echo esc_js(wp_create_nonce(self::IFRAME_LOADED_ACTION)); ?>'));
                } catch (e) {
                    // The note is informational only.
                }
            };

            var checkIyziInit = function () {
                if (typeof iyziInit !== 'undefined') {
                    document.getElementById('<?php echo esc_js(self::LOADING_ID); ?>').style.display = 'none';
                    document.getElementById('<?php echo esc_js(self::INFO_BOX_ID); ?>').style.display = 'block';
                    document.getElementById('<?php echo esc_js(self::CHECKOUT_FORM_ID); ?>').style.display = 'block';
                    iyzicoNotifyIframeLoaded();
                    return;
                }
                // Henüz yüklenmediyse tekrar dene
                setTimeout(checkIyziInit, 100);
            };

            // Sayfa yüklendiğinde kontrol etmeye başla
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', checkIyziInit);
            } else {
                checkIyziInit();
            }
        </script>
        <?php
    }

    /**
     * @return void
     */
    public function renderLoadingHtml(): void
    {
        printf(
            '<div id="%s">
                <div class="loading"></div>
                <div class="brand">
                    <p>iyzico</p>
                </div>
            </div>',
            esc_attr(self::LOADING_ID)
        );
    }
}
