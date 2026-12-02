<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\WooCommerce\Services;

// Classes
use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\Payment;
use BeycanPress\CryptoPayLite\WooCommerce\Gateway\CryptoPay as Gateway;
use BeycanPress\CryptoPayLite\WooCommerce\Services\Payment as WcPayment;
// Types
use BeycanPress\CryptoPayLite\Types\Order\OrderType;
use BeycanPress\CryptoPayLite\Types\Transaction\ParamsType;

class Checkout extends \WC_Checkout
{
    /**
     * @return void
     */
    public function __construct()
    {
        add_action('woocommerce_receipt_cryptopay_lite', [$this, 'init'], 1);
    }

    /**
     * @param int $orderId
     * @return void
     */
    public function init(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if ('pending' != $order->get_status()) {
            admin_init($order->get_checkout_order_received_url());
            exit();
        } else {
            $id = (int) $order->get_id();
            $amount = (float) $order->get_total();
            $currency = strtoupper($order->get_currency());

            // WooCommerce opened this page with the order key, the payment
            // requests carry it so a guest order is paid only by its owner
            echo (new Payment('woocommerce'))
            ->setOrder(OrderType::fromArray([
                'id' => $id,
                'amount' => $amount,
                'currency' => $currency,
            ]))
            ->setParams(ParamsType::fromArray(['orderKey' => $order->get_order_key()]))
            ->html(loading:true);
        }
    }

    /**
     * The order of a checkout paid on the checkout page, created pending payment
     * (with the account made at checkout) before the buyer is shown the amount.
     * WooCommerce gives the buyer's pending order (order_awaiting_payment) back
     * while the cart is the same, so asking again creates no second order. The
     * cart stays until WooCommerce empties it once the order is paid.
     * @param array<mixed> $data the posted checkout data
     * @return \WC_Order
     */
    public function createPendingOrder(array $data): \WC_Order
    {
        $awaiting = absint(WC()->session->get('order_awaiting_payment'));

        $this->process_customer($data);

        // one request at a time for the order this cart may give back (see RestAPI::createTransaction())
        if ($awaiting && !Helpers::lockOrder('woocommerce', $awaiting)) {
            throw new \Exception(esc_html__('Too many payment requests, please try again later.', 'cryptopay'));
        }

        try {
            // create_order() would give back, and change, an order whose payment is waiting for the blockchain;
            // were it to fail then, WooCommerce would release that order's coupon holds while the payment still
            // completes it. Such an order gets no new quote either (Payment::getPayableOrder()).
            $awaitingOrder = $awaiting ? wc_get_order($awaiting) : null;
            if (
                $awaitingOrder instanceof \WC_Order && $this->resumes($awaitingOrder) &&
                WcPayment::hasPayment($awaitingOrder)
            ) {
                throw new \Exception(esc_html__(
                    'A payment for this order is already being verified. Please wait until it is confirmed.',
                    'cryptopay'
                ));
            }

            $orderId = $this->createOrResumeOrder($data);
        } finally {
            if ($awaiting) {
                Helpers::unlockOrder('woocommerce', $awaiting);
            }
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof \WC_Order) {
            throw new \Exception(__('Unable to create order.', 'woocommerce'));
        }

        if ($order->get_id() !== $awaiting) {
            do_action('woocommerce_checkout_order_processed', $order->get_id(), $data, $order);
            $order->add_order_note(
                esc_html__(
                    'Customer has chosen CryptoPay payment method, payment is pending.',
                    'cryptopay'
                )
            );
        }

        // a failed order WooCommerce gave back waits for its payment again
        if (!$order->has_status('pending')) {
            $order->update_status('pending');
        }

        WC()->session->set('cp_order_id', $order->get_id());
        WC()->session->set('order_awaiting_payment', $order->get_id());

        return $order;
    }

    /**
     * create_order(), which gives the buyer's own order back while the cart is the same. That order
     * already holds the cart's coupons, and create_order() would hold each once more (a coupon of
     * one use: refused, the order's own hold counted); the order keeps the holds it has instead,
     * none is released. If create_order() fails after it gave the order back, WooCommerce has
     * released the order's coupon holds (and, in some versions, removed its items), but the order
     * keeps its coupons and its discounted total: it is cancelled, unless a payment of it is
     * already recorded.
     * @param array<mixed> $data the posted checkout data
     * @return int the order's id
     */
    private function createOrResumeOrder(array $data): int
    {
        $resumed = 0;
        $keepHolds = false;

        $onResume = function (mixed $orderId) use (&$resumed, &$keepHolds, $data): void {
            $resumed = absint($orderId);
            $order = wc_get_order($resumed);
            $keepHolds = $order instanceof \WC_Order && Gateway::ID === $order->get_payment_method() &&
                $this->holdsCartCoupons($order, (string) ($data['billing_email'] ?? ''));
        };
        // create_order() holds the coupons right after it gives the order back: with a hold time of
        // 0 WooCommerce holds nothing; the order is saved after woocommerce_checkout_create_order
        $holdMinutes = function (mixed $minutes) use (&$keepHolds): mixed {
            return $keepHolds ? 0 : $minutes;
        };
        $holdsKept = function () use (&$keepHolds): void {
            $keepHolds = false;
        };

        add_action('woocommerce_resume_order', $onResume);
        add_filter('woocommerce_coupon_hold_minutes', $holdMinutes, PHP_INT_MAX);
        add_action('woocommerce_checkout_create_order', $holdsKept, PHP_INT_MIN);

        try {
            $orderId = $this->create_order($data);
        } finally {
            remove_action('woocommerce_resume_order', $onResume);
            remove_filter('woocommerce_coupon_hold_minutes', $holdMinutes, PHP_INT_MAX);
            remove_action('woocommerce_checkout_create_order', $holdsKept, PHP_INT_MIN);
        }

        if (is_wp_error($orderId)) {
            $order = $resumed ? wc_get_order($resumed) : null;

            if (
                $order instanceof \WC_Order && Gateway::ID === $order->get_payment_method() &&
                $order->has_status(['pending', 'failed']) && !WcPayment::hasPayment($order)
            ) {
                $order->update_status('cancelled', esc_html__(
                    'The checkout could not give this order back to the customer, so it is cancelled.',
                    'cryptopay'
                ));
            }

            throw new \Exception($orderId->get_error_message());
        }

        return absint($orderId);
    }

    /**
     * WooCommerce's own condition for create_order() to give this order back
     * instead of making a new one (WC_Checkout::create_order()): the session's
     * order awaiting payment, made from the same cart (its items and total),
     * pending payment or failed.
     * @param \WC_Order $order
     * @return bool
     */
    public function resumes(\WC_Order $order): bool
    {
        return absint(WC()->session->get('order_awaiting_payment')) === $order->get_id() &&
            $order->has_cart_hash(WC()->cart->get_cart_hash()) &&
            $order->has_status(['pending', 'failed']);
    }

    /**
     * The order holds every coupon of the cart that has a usage limit, unexpired, as create_order()
     * would hold it now: per customer, for the same user ID or e-mail address.
     * @param \WC_Order $order
     * @param string $billingEmail the posted billing e-mail address
     * @return bool
     */
    private function holdsCartCoupons(\WC_Order $order, string $billingEmail): bool
    {
        $store = $order->get_data_store();
        $alias = get_current_user_id() ? (string) get_current_user_id() : sanitize_email($billingEmail);

        foreach (WC()->cart->get_applied_coupons() as $code) {
            $coupon = new \WC_Coupon($code);
            $id = $coupon->get_id();

            if (
                (0 < $coupon->get_usage_limit() &&
                    !CouponDataStore::countHolds($id, $store->get_coupon_held_keys($order, $id))) ||
                (0 < $coupon->get_usage_limit_per_user() &&
                    !CouponDataStore::countHolds($id, $store->get_coupon_held_keys_for_users($order, $id), [$alias]))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only when the payment request names no order (see Payment::beforePaymentStarted()).
     * @param int $userId
     * @param array<mixed> $data
     * @return \WC_Order
     */
    public function createOrder(int $userId, array $data): \WC_Order
    {
        $this->update_session($data);
        $this->process_customer($data);
        $orderId = $this->create_order($data);
        $order = wc_get_order($orderId);

        if (is_wp_error($orderId)) {
            throw new \Exception($orderId->get_error_message());
        }

        if (!$order) {
            throw new \Exception(__('Unable to create order.', 'woocommerce'));
        }

        do_action('woocommerce_checkout_order_processed', $orderId, $data, $order);

        $order->calculate_totals();
        $order->update_meta_data(
            '_customer_user',
            $userId
        );
        $order->add_order_note(
            esc_html__(
                'Customer has chosen CryptoPay payment method, payment is pending.',
                'cryptopay'
            )
        );
        WC()->session->set(
            'cp_order_id',
            $orderId
        );
        WC()->session->set(
            'order_awaiting_payment',
            $orderId
        );
        wc_empty_cart();
        return $order;
    }
}
