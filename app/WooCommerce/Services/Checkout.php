<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\WooCommerce\Services;

// Classes
use BeycanPress\CryptoPayLite\Payment;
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
        $orderId = $this->create_order($data);

        if (is_wp_error($orderId)) {
            throw new \Exception($orderId->get_error_message());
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
     * The order holds the cart's coupons again, as create_order() holds them,
     * after Payment::releaseCouponHolds() released them for the cart's checks.
     * @param \WC_Order $order
     * @return void
     * @throws \Exception when a coupon's usage limit is reached meanwhile
     */
    public function holdCoupons(\WC_Order $order): void
    {
        try {
            $order->hold_applied_coupons($order->get_billing_email());
        } finally {
            // the coupons it could hold before an error too, as WooCommerce keeps them
            $order->save_meta_data();
        }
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
