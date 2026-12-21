<?php

namespace Iyzico\IyzipayWoocommerce\Common\Helpers;

defined('ABSPATH') || exit;

use Iyzipay\Model\Address;
use Iyzipay\Model\BasketItem;
use Iyzipay\Model\BasketItemType;
use Iyzipay\Model\Buyer;
use WC_Order;

class DataFactory
{
    protected $priceHelper;

    public function __construct()
    {
        $this->priceHelper = new PriceHelper();
    }

    /**
     * Builds the iyzico request data from the persisted order (never from the live cart/catalog).
     */
    public function prepareCheckoutData($customer, WC_Order $order)
    {
        $data = [
            'buyer' => $this->createBuyer($customer, $order),
            'billingAddress' => $this->createAddress($order, 'billing'),
            'shippingAddress' => $this->createAddress($order, 'shipping'),
            'basketItems' => $this->createBasket($order),
        ];

        if (!$this->orderHasPhysicalProduct($order)) {
            unset($data['shippingAddress']);
        }

        return $data;
    }

    protected function orderHasPhysicalProduct(WC_Order $order)
    {
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($product && !$product->is_virtual()) {
                return true;
            }
        }

        return false;
    }

    protected function createBuyer($customer, WC_Order $order)
    {

        $ipAddress = '127.0.0.1';

        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ipAddress = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }

        $buyer = new Buyer();
        $buyer->setId($this->validateStringVal($customer->ID));
        $buyer->setName($this->validateStringVal($order->get_billing_first_name()));
        $buyer->setSurname($this->validateStringVal($order->get_billing_last_name()));
        $buyer->setIdentityNumber("11111111111");
        $buyer->setEmail($this->validateStringVal($order->get_billing_email()));
        $buyer->setRegistrationDate(gmdate('Y-m-d H:i:s'));
        $buyer->setLastLoginDate(gmdate('Y-m-d H:i:s'));
        $buyer->setRegistrationAddress($this->validateStringVal($order->get_billing_address_1()).' '.$this->validateStringVal($order->get_billing_address_2()));
        $buyer->setCity($this->validateStringVal($order->get_billing_city()));
        $buyer->setCountry($this->validateStringVal($order->get_billing_country()));
        $buyer->setZipCode($this->validateStringVal($order->get_billing_postcode()));
        $buyer->setIp($this->validateStringVal($ipAddress));
        $buyer->setGsmNumber($this->validateStringVal($order->get_billing_phone()));

        return $buyer;
    }

    protected function validateStringVal($string)
    {
        if (empty($string)) {
            return 'UNKNOWN';
        }

        if (is_null($string)) {
            return 'UNKNOWN';
        }

        if (strlen($string) <= 0) {
            return 'UNKNOWN';
        }

        // Same byte limit, but never split a multi-byte character (json_encode would fail on it).
        if (function_exists('mb_strcut')) {
            return mb_strcut((string) $string, 0, 249, 'UTF-8');
        }

        return substr($string, 0, 249);
    }

    protected function createAddress(WC_Order $order, string $type)
    {
        $isTypeBilling = $type === "billing";

        $firstName = $this->validateStringVal($isTypeBilling ? $order->get_billing_first_name() : $order->get_shipping_first_name());
        $lastName = $this->validateStringVal($isTypeBilling ? $order->get_billing_last_name() : $order->get_shipping_last_name());
        $contactName = $firstName.' '.$lastName;

        $city = $this->validateStringVal($isTypeBilling ? $order->get_billing_city() : $order->get_shipping_city());
        $country = $this->validateStringVal($isTypeBilling ? $order->get_billing_country() : $order->get_shipping_country());
        $address1 = $this->validateStringVal($isTypeBilling ? $order->get_billing_address_1() : $order->get_shipping_address_1());
        $address2 = $this->validateStringVal($isTypeBilling ? $order->get_billing_address_2() : $order->get_shipping_address_2());
        $fullAddress = trim($address1.' '.$address2);
        $zipCode = $isTypeBilling ? $order->get_billing_postcode() : $order->get_shipping_postcode();

        $address = new Address();
        $address->setContactName($contactName);
        $address->setCity($city);
        $address->setCountry($country);
        $address->setAddress($fullAddress);
        $address->setZipCode($zipCode);

        return $address;
    }

    /**
     * Basket lines come from persisted order lines, all tax-inclusive (same policy as shipping),
     * after coupons. The sum is then reconciled to the order total so that price == paidPrice.
     */
    protected function createBasket(WC_Order $order)
    {
        $lines = [];

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $amount = round((float) $item->get_total() + (float) $item->get_total_tax(), 2);

            $productId = (int) $item->get_product_id();
            $variationId = (int) $item->get_variation_id();
            $basketItemId = $variationId ?: $productId;

            if (!$basketItemId && $product) {
                $basketItemId = $product->get_sku();
            }

            $categoryProductId = $productId ?: ($product ? $product->get_id() : 0);
            $categories = $categoryProductId ? get_the_terms($categoryProductId, 'product_cat') : false;

            $category1 = '';
            if ($categories && !is_wp_error($categories)) {
                $category1 = implode(', ', wp_list_pluck($categories, 'name'));
            }

            $lines[] = [
                'id' => (string) $basketItemId,
                'name' => $item->get_name(),
                'category' => $category1,
                'type' => ($product && $product->is_virtual()) ? BasketItemType::VIRTUAL : BasketItemType::PHYSICAL,
                'amount' => $amount,
            ];
        }

        if ($this->orderHasShippingPrice($order)) {
            $lines[] = [
                'id' => 'SHIPPING',
                'name' => 'Shipping',
                'category' => 'Shipping',
                'type' => BasketItemType::PHYSICAL,
                'amount' => round((float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2),
            ];
        }

        foreach ($order->get_fees() as $fee) {
            $lines[] = [
                'id' => 'FEE-'.$fee->get_id(),
                'name' => $fee->get_name(),
                'category' => 'Fee',
                'type' => BasketItemType::VIRTUAL,
                'amount' => round((float) $fee->get_total() + (float) $fee->get_total_tax(), 2),
            ];
        }

        $lines = $this->reconcileLines($lines, round((float) $order->get_total(), 2));

        if (empty($lines)) {
            return $this->oneProductCalc($order);
        }

        $basketItems = [];
        foreach ($lines as $line) {
            $basketItem = new BasketItem();
            $basketItem->setId($this->validateStringVal($line['id']));
            $basketItem->setName($this->validateStringVal($line['name']));
            $basketItem->setCategory1($this->validateStringVal($line['category']));
            $basketItem->setItemType($line['type']);
            $basketItem->setPrice($this->priceHelper->priceParser(number_format($line['amount'], 2, '.', '')));
            $basketItems[] = $basketItem;
        }

        return $basketItems;
    }

    /**
     * Distributes any difference between the line sum and the order total (negative fees,
     * rounding) proportionally over the positive lines, so the basket always sums to the total.
     *
     * @param array $lines
     * @param float $orderTotal
     * @return array Lines with strictly positive amounts that sum exactly to $orderTotal.
     */
    protected function reconcileLines(array $lines, float $orderTotal)
    {
        $positive = array_values(array_filter($lines, function ($line) {
            return $line['amount'] > 0;
        }));

        if ($orderTotal <= 0 || empty($positive)) {
            return [];
        }

        // Work in cents to avoid float drift.
        $targetCents = (int) round($orderTotal * 100);
        $cents = array_map(function ($line) {
            return (int) round($line['amount'] * 100);
        }, $positive);
        $sumCents = array_sum($cents);

        if ($sumCents !== $targetCents) {
            $scaled = [];
            foreach ($cents as $i => $value) {
                $scaled[$i] = (int) floor($value * $targetCents / $sumCents);
            }

            // Hand out the remaining cents to the largest lines first.
            $remainder = $targetCents - array_sum($scaled);
            $rank = array_keys($cents);
            usort($rank, function ($a, $b) use ($cents) {
                return $cents[$b] <=> $cents[$a];
            });
            for ($k = 0; $remainder > 0; $k = ($k + 1) % count($rank), $remainder--) {
                $scaled[$rank[$k]]++;
            }

            $cents = $scaled;
        }

        $result = [];
        foreach ($positive as $i => $line) {
            if ($cents[$i] <= 0) {
                continue;
            }
            $line['amount'] = $cents[$i] / 100;
            $result[] = $line;
        }

        // A line that rounded down to zero was dropped; give its share back to the largest line.
        $resultCents = (int) round(array_sum(array_column($result, 'amount')) * 100);
        if (!empty($result) && $resultCents !== $targetCents) {
            $largest = array_keys(array_column($result, 'amount'), max(array_column($result, 'amount')))[0];
            $result[$largest]['amount'] = ((int) round($result[$largest]['amount'] * 100) + $targetCents - $resultCents) / 100;
        }

        return $result;
    }

    protected function orderHasShippingPrice(WC_Order $order)
    {
        return $order->get_shipping_total() > 0;
    }

    protected function oneProductCalc($order)
    {
        $basketItems = [];
        
        $basketItem = new BasketItem();
        $basketItem->setId($this->validateStringVal($order->get_id()));
        $basketItem->setPrice($this->priceHelper->priceParser(round($order->get_total(), 2)));
        $basketItem->setName($this->validateStringVal('Woocommerce - Custom Order Page'));
        $basketItem->setCategory1($this->validateStringVal('Custom Order Page'));
        $basketItem->setItemType(BasketItemType::PHYSICAL);
        
        $basketItems[] = $basketItem;

        return $basketItems;
    }

    public function createPrice(array $cart)
    {
        $price = 0.00;

        foreach ($cart as $item) {
            $price += (float) $item->getPrice();
        }

        return $this->priceHelper->priceParser(round($price, 2));
    }

    /**
     * Request JSON for the request log with buyer PII masked; keeps enough to debug.
     */
    public function maskRequestForLog($requestJson)
    {
        $data = json_decode((string) $requestJson, true);
        if (!is_array($data)) {
            return '[request could not be encoded]';
        }

        if (isset($data['buyer']) && is_array($data['buyer'])) {
            foreach (['name', 'surname', 'registrationAddress'] as $field) {
                if (isset($data['buyer'][$field])) {
                    $data['buyer'][$field] = $this->maskValue($data['buyer'][$field]);
                }
            }
            if (isset($data['buyer']['email'])) {
                $data['buyer']['email'] = $this->maskEmail($data['buyer']['email']);
            }
            if (isset($data['buyer']['gsmNumber'])) {
                $data['buyer']['gsmNumber'] = '***'.substr((string) $data['buyer']['gsmNumber'], -2);
            }
            if (isset($data['buyer']['ip'])) {
                $data['buyer']['ip'] = preg_replace('/[^.:]+$/', '***', (string) $data['buyer']['ip']);
            }
        }

        foreach (['billingAddress', 'shippingAddress'] as $type) {
            if (isset($data[$type]) && is_array($data[$type])) {
                foreach (['contactName', 'address'] as $field) {
                    if (isset($data[$type][$field])) {
                        $data[$type][$field] = $this->maskValue($data[$type][$field]);
                    }
                }
            }
        }

        return (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function maskValue($value)
    {
        $value = (string) $value;
        if ($value === '' || $value === 'UNKNOWN') {
            return $value;
        }

        return mb_substr($value, 0, 1).'***';
    }

    protected function maskEmail($email)
    {
        $email = (string) $email;
        $at = strrpos($email, '@');
        if ($at === false) {
            return $this->maskValue($email);
        }

        return mb_substr($email, 0, 1).'***'.substr($email, $at);
    }
}
