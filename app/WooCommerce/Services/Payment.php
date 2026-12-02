<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\WooCommerce\Services;

// Classes
use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\Models\OrderTransaction;
use BeycanPress\CryptoPayLite\Payment as CryptoPay;
use BeycanPress\CryptoPayLite\PluginHero\Http\Request;
use BeycanPress\CryptoPayLite\PluginHero\Http\Response;
use BeycanPress\CryptoPayLite\WooCommerce\Gateway\CryptoPay as Gateway;
// Types
use BeycanPress\CryptoPayLite\Types\Order\OrderType;
use BeycanPress\CryptoPayLite\Types\Network\NetworkType;
use BeycanPress\CryptoPayLite\Types\Network\CurrencyType;
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Transaction\ParamsType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;

class Payment
{
    /**
     * Order meta: the buyer cookie's hash of the browser that made the order at
     * the checkout, see isCheckoutBuyer().
     */
    private const CHECKOUT_BUYER = '_cpl_checkout_buyer';

    /**
     * @var Checkout
     */
    private Checkout $checkout;

    /**
     * The order whose coupon holds releaseCouponHolds() released in this request.
     * @var \WC_Order|null
     */
    private ?\WC_Order $releasedOrder = null;

    /**
     * @return void
     */
    public function __construct()
    {
        $this->checkout = new Checkout();

        // Redefine the order in the init process to avoid manipulation
        Hook::addFilter('init_woocommerce', [$this, 'init']);

        // WooCommerce hooks
        add_action('woocommerce_after_add_to_cart_form', [$this, 'instant'], 30);
        add_action('woocommerce_checkout_order_processed', [$this, 'orderProcessed'], 105, 3);
        add_action('woocommerce_checkout_process', [$this, 'releaseCouponHolds']);
        // late: it ends the request, so every other validator has added its errors before; only
        // the gateway's own guard comes after it (see Gateway::checkPaymentReceivingArea())
        add_action('woocommerce_after_checkout_validation', [$this, 'checkoutValidation'], PHP_INT_MAX - 1, 2);

        // CryptoPay Payment Hooks
        Hook::addFilter('payment_redirect_urls_woocommerce', [$this, 'paymentRedirectUrls']);
        Hook::addFilter('before_payment_started_woocommerce', [$this, 'beforePaymentStarted']);
        Hook::addAction('payment_finished_woocommerce', [$this, 'paymentFinished']);
    }

    /**
     * @param PaymentDataType $data
     * @return PaymentDataType
     */
    public function init(PaymentDataType $data): PaymentDataType
    {
        $paymentCurrency = $data->getOrder()->getPaymentCurrency();

        if ($data->getParams()->get('instant')) {
            [$product, $quantity] = $this->getInstantProduct($data, true);

            $data->setOrder(OrderType::fromArray([
                'currency' => get_woocommerce_currency(),
                'amount' => (float) $product->get_price() * $quantity,
                'paymentCurrency' => $paymentCurrency->toArray()
            ]));
        } elseif ($data->getOrder()->getId()) {
            $order = $this->getPayableOrder($data);

            $data->setOrder(OrderType::fromArray([
                'id' => $order->get_id(),
                'amount' => $order->get_total(),
                'currency' => $order->get_currency(),
                'paymentCurrency' => $paymentCurrency?->toArray()
            ]));
        }

        return $data;
    }

    /**
     * Instant payments are taken only while the setting is on, and only for a
     * product that can really be bought in a whole, positive quantity.
     * @param PaymentDataType $data
     * @param bool $checkStock stock is checked before the payment, not after
     * the money has already moved
     * @return array{0: \WC_Product, 1: int}
     */
    private function getInstantProduct(PaymentDataType $data, bool $checkStock): array
    {
        if (!Helpers::getSetting('acceptInstantPayments')) {
            throw new \Exception(esc_html__('Instant payments are not accepted.', 'cryptopay'));
        }

        $product = wc_get_product(absint($data->getParams()->get('productId')));
        $quantity = filter_var($data->getParams()->get('quantity'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1]
        ]);

        if (
            !$product instanceof \WC_Product ||
            false === $quantity ||
            !$product->is_purchasable() ||
            $product->get_price() <= 0 ||
            $this->hasExtraCosts($product)
        ) {
            throw new \Exception(esc_html__('This product cannot be bought with an instant payment.', 'cryptopay'));
        }

        if ($checkStock && (!$product->is_in_stock() || !$product->has_enough_stock($quantity))) {
            throw new \Exception(esc_html__('This product is out of stock.', 'cryptopay'));
        }

        return [$product, $quantity];
    }

    /**
     * An instant payment is quoted and verified at price x quantity, so it
     * cannot carry tax or shipping: the order would be completed for less
     * than its total.
     * @param \WC_Product $product
     * @return bool
     */
    private function hasExtraCosts(\WC_Product $product): bool
    {
        return $product->needs_shipping() || (wc_tax_enabled() && $product->is_taxable());
    }

    /**
     * An existing order can be paid only if it is a CryptoPay order that still
     * waits for its payment and, when it has a customer, only by that customer;
     * a guest order only with its order key, as WooCommerce itself asks. The
     * browser that made the order at the checkout pays it too (isCheckoutBuyer()).
     * @param PaymentDataType $data
     * @return \WC_Order
     */
    private function getPayableOrder(PaymentDataType $data): \WC_Order
    {
        $order = wc_get_order($data->getOrder()->getId());

        if (
            !$order instanceof \WC_Order ||
            Gateway::ID !== $order->get_payment_method() ||
            !$order->has_status(['pending', 'failed', 'on-hold']) ||
            $order->get_total() <= 0 ||
            (!$this->isCheckoutBuyer($order) && (
                ($order->get_customer_id() && $order->get_customer_id() !== $data->getUserId()) ||
                (!$order->get_customer_id() && !hash_equals(
                    $order->get_order_key(),
                    (string) $data->getParams()->get('orderKey')
                ))
            ))
        ) {
            throw new \Exception(esc_html__('This order cannot be paid.', 'cryptopay'));
        }

        if ($this->hasPayment($order, (string) $data->getHash())) {
            throw new \Exception(esc_html__(
                'A payment for this order is already being verified. Please wait until it is confirmed.',
                'cryptopay'
            ));
        }

        return $order;
    }

    /**
     * A payment of the order that is waiting for the blockchain (processing, or
     * pending with a reminder e-mail) or was verified: the order is not quoted
     * or paid again meanwhile. create-transaction cannot empty the cart (Lite's
     * routes have no WooCommerce session since WooCommerce 11.1), so a cp_init
     * with the same cart gives this order back. The same transaction sent again
     * is not counted: create-transaction answers it as a repeated request.
     * @param \WC_Order $order
     * @param string $hash the request's transaction hash, if any
     * @return bool
     */
    private function hasPayment(\WC_Order $order, string $hash): bool
    {
        $statuses = [Status::PROCESSING->getValue(), Status::PENDING->getValue(), Status::VERIFIED->getValue()];

        return (new OrderTransaction())->getCount([
            'orderId' => $order->get_id(),
            ['status', 'IN', $statuses],
            ['hash', '!=', $hash],
        ]) > 0;
    }

    /**
     * A checkout paid on the checkout page has its order, and the account made
     * at checkout, from cp_init on (see checkoutValidation()). The payment routes
     * act as that account only with a REST nonce, which the page, made before the
     * account, does not have, and the browser has no order key. So cp_init binds
     * the order to the browser it quoted: the hash of its buyer cookie (HttpOnly,
     * SameSite=Lax, so no other site's POST carries it). It counts in a real POST
     * only: a link from another site is a GET that carries the cookie, and
     * WordPress serves a GET with ?_method=POST as a POST route.
     * @param \WC_Order $order
     * @return bool
     */
    private function isCheckoutBuyer(\WC_Order $order): bool
    {
        $buyer = Helpers::getBuyerHash();
        $bound = $order->get_meta(self::CHECKOUT_BUYER);

        return 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && !is_null($buyer) &&
            is_string($bound) && '' !== $bound && hash_equals($bound, $buyer);
    }

    /**
     * @return void
     */
    public function instant(): void
    {
        if (!Helpers::getSetting('acceptInstantPayments')) {
            return;
        }

        global $product;

        if (!$product->is_in_stock()) {
            return;
        }

        if ($product->get_price() <= 0) {
            return;
        }

        if ($this->hasExtraCosts($product)) {
            return;
        }

        if (!is_singular('product')) {
            return;
        }

        Hook::addFilter('js_variables', function (array $vars) use ($product) {
            return array_merge($vars, [
                'instant' => [
                    'productId' => $product->get_id(),
                    'amount' => $product->get_price(),
                    'currency' => get_woocommerce_currency(),
                    'decimals' => get_option('woocommerce_price_num_decimals'),
                ]
            ]);
        });

        $cryptopay = (new CryptoPay('woocommerce'))->modal();

        Helpers::viewEcho('instant', [
            'product' => $product,
            'cryptopay' => $cryptopay
        ]);
    }

    /**
     * @param integer $orderId
     * @param array<mixed> $data
     * @param object $order
     * @return void
     */
    public function orderProcessed(int $orderId, array $data, object $order): void
    {
        /** @var \WC_Order $order */
        if (Gateway::ID == $order->get_payment_method() && function_exists('wcs_get_subscriptions_for_order')) {
            /** @var \WC_Order_Item $item */
            foreach ($order->get_items() as $item) {
                $subs = wcs_get_subscriptions_for_order($item->get_order_id(), ['order_type' => 'any']);
                if (!empty($subs)) {
                    /** @var \WC_Subscription $sub */
                    foreach ($subs as $sub) {
                        $sub->set_requires_manual_renewal(true);
                        $sub->save();
                    }
                }
            }
        }
    }

    /**
     * A cp_init gives the checkout's own pending order back (see Checkout::createPendingOrder()), but
     * WooCommerce counts the coupons that order holds as used: validating the cart again would remove
     * a coupon whose last use the buyer's own order holds, and quote a second order without it. So the
     * order's holds are released before WooCommerce calculates and validates the cart, but only while
     * create_order() would give that order back (Checkout::resumes(): the same cart and total), and
     * create_order() holds them again for it. Any other way the request goes on, the order holds its
     * coupons again: when create_order() makes a new order instead (this request changed the total, as
     * a posted address with another tax or shipping rate does, or another plugin makes the order) and
     * when the request ends without an order (an error notice). An order that keeps its discount
     * without its hold would let another order take the coupon's last use.
     * @return void
     */
    public function releaseCouponHolds(): void
    {
        if (
            !wp_doing_ajax() || 'true' !== ($_POST['cp_init'] ?? 'false') ||
            Gateway::ID !== ($_POST['payment_method'] ?? '') ||
            'checkout' !== Helpers::getSetting('paymentReceivingArea')
        ) {
            return;
        }

        $order = wc_get_order(absint(WC()->session->get('cp_order_id')));

        if (
            $order instanceof \WC_Order &&
            Gateway::ID === $order->get_payment_method() &&
            $this->checkout->resumes($order)
        ) {
            $order->get_data_store()->release_held_coupons($order);
            $this->releasedOrder = $order;

            add_action('woocommerce_resume_order', [$this, 'couponHoldsResumed']);
            add_filter('woocommerce_create_order', [$this, 'holdCouponsForNewOrder'], PHP_INT_MAX);
            add_action('shutdown', [$this, 'holdReleasedCoupons'], 1);
        }
    }

    /**
     * create_order() gives the released order back, and holds its coupons again itself.
     * @param mixed $orderId
     * @return void
     */
    public function couponHoldsResumed(mixed $orderId): void
    {
        if ($this->releasedOrder && $this->releasedOrder->get_id() === absint($orderId)) {
            $this->releasedOrder = null;
        }
    }

    /**
     * create_order() is about to make a new order, or another plugin made one: the released
     * order holds its coupons first, so the new order gets a coupon only while its usage limit
     * allows. An error here stops create_order(), and the cp_init answers it.
     * @param mixed $orderId the order another plugin made, if any
     * @return mixed
     */
    public function holdCouponsForNewOrder(mixed $orderId): mixed
    {
        if ($this->releasedOrder && ($orderId || !$this->checkout->resumes($this->releasedOrder))) {
            $order = $this->releasedOrder;
            $this->releasedOrder = null;
            $this->checkout->holdCoupons($order);
        }

        return $orderId;
    }

    /**
     * The request ends and create_order() did not give the released order back: it holds its
     * coupons again.
     * @return void
     */
    public function holdReleasedCoupons(): void
    {
        if (!$this->releasedOrder) {
            return;
        }

        $order = $this->releasedOrder;
        $this->releasedOrder = null;

        try {
            $this->checkout->holdCoupons($order);
        } catch (\Exception $e) {
            // a coupon's last use was taken meanwhile: nothing is left to hold
            Helpers::debug($e->getMessage(), 'ERROR', $e);
        }
    }

    /**
     * @param array<mixed> $data
     * @param object $errors
     * @return void
     */
    public function checkoutValidation(array $data, object $errors): void
    {
        $paymentMethod = WC()->session->get('chosen_payment_method');
        if (
            Gateway::ID == $paymentMethod && wp_doing_ajax() &&
            'checkout' == Helpers::getSetting('paymentReceivingArea')
        ) {
            // The session is stored in plain text in the database, so the
            // account password is never kept there. It is read again from the
            // checkout form sent with the payment, when the order is created.
            WC()->session->set('cp_posted_data', self::withoutPasswords(array_merge($_POST, $data)));

            if (!is_user_logged_in()) {
                $guestCheckout = 'yes' === get_option('woocommerce_enable_guest_checkout');
                $createAccount = 'yes' === get_option('woocommerce_enable_signup_and_login_from_checkout');
                $createAccountEnabled = isset($_POST['createaccount']) && '1' === $_POST['createaccount'];

                if ((!$guestCheckout || $createAccountEnabled) && $createAccount) {
                    $useEmailAsLogin = 'yes' === get_option('woocommerce_registration_generate_username');
                    if ($useEmailAsLogin) {
                        if (email_exists(sanitize_email($_POST['billing_email']))) {
                            $errors->add(
                                'cryptopay',
                                esc_html__(
                                    'An account is already registered with your email address. Please login.',
                                    'cryptopay'
                                )
                            );
                        }
                    } else {
                        if (username_exists(sanitize_user($_POST['account_username']))) {
                            $errors->add(
                                'cryptopay',
                                esc_html__(
                                    'An account is already registered with your username. Please login.',
                                    'cryptopay'
                                )
                            );
                        }
                    }
                }
            }


            // WooCommerce's own checks (cart items, stock, coupons) and other plugins can refuse the
            // checkout with an error notice only: as in WooCommerce, no order is created then
            if (!empty($errors->errors) || wc_notice_count('error') > 0) {
                foreach ($errors->errors as $code => $codeMessages) {
                    $data = $errors->get_error_data($code);
                    foreach ($codeMessages as $message) {
                        wc_add_notice($message, 'error', $data);
                    }
                }

                if (!isset(WC()->session->reload_checkout)) {
                    $messages = wc_print_notices(true);
                }

                $data = [
                    'refresh' => isset(WC()->session->refresh_totals),
                    'reload'  => isset(WC()->session->reload_checkout),
                ];

                unset(WC()->session->refresh_totals, WC()->session->reload_checkout);

                Response::error((isset($messages) ? $messages : ''), null, $data);
            }

            // if needed to init data
            if ('true' === ($_POST['cp_init'] ?? 'false')) {
                // get init data
                $request = new Request();
                $params = json_decode($request->getParam('cp_params'));
                $network = json_decode($request->getParam('cp_network'));
                $currency = json_decode($request->getParam('cp_currency'));

                // only a network and a currency this site offers
                $network = Helpers::resolveNetwork(NetworkType::fromObject(is_object($network) ? $network : null));
                $currency = $network ? Helpers::resolveCurrency(
                    $network,
                    CurrencyType::fromObject(is_object($currency) ? $currency : null)
                ) : null;

                if (!$network || !$currency) {
                    Response::error(esc_html__('This network or currency is not available!', 'cryptopay'));
                }

                try {
                    // The order (and the account made at checkout) exists before the buyer pays,
                    // pending payment, and the quote is made for it: its id, total and currency.
                    // The payment routes (?rest_route=) have no WooCommerce session or cart since
                    // WooCommerce 11.1, so they could not make it after the payment. Asked again
                    // with the same cart, WooCommerce gives the same order back.
                    $wcOrder = $this->checkout->createPendingOrder($data);

                    $order = OrderType::fromArray([
                        'id' => $wcOrder->get_id(),
                        'amount' => (float) $wcOrder->get_total(),
                        'currency' => $wcOrder->get_currency()
                    ])->setPaymentCurrency($currency);

                    // paid as this order, never as an instant purchase; a guest order's key is set here
                    $params = ParamsType::fromObject(is_object($params) ? $params : null);
                    unset($params->all()->instant);
                    $params->set('orderKey', $wcOrder->get_order_key());

                    $init = (new CryptoPay('woocommerce'))->setOrder($order)
                        ->setParams($params)
                        ->init($network);

                    // the browser just quoted pays this order (see isCheckoutBuyer())
                    $wcOrder->update_meta_data(self::CHECKOUT_BUYER, (string) Helpers::getBuyerHash());
                    $wcOrder->save();

                    // The init keeps the order id: the payment app sends it with the price
                    // refresh and create-transaction, which pay this order.
                    Response::success(esc_html__('Success', 'cryptopay'), [
                        'init' => $init->prepareForJsSide()
                    ]);
                } catch (\Exception $e) {
                    // WooCommerce's and other plugins' messages, which checkout.js shows as HTML
                    Response::error(wc_kses_notice($e->getMessage()));
                }
            }

            Response::success();
        }
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed> the data without any password field
     */
    public static function withoutPasswords(array $data): array
    {
        foreach ($data as $key => $value) {
            if (false !== stripos((string) $key, 'password')) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::withoutPasswords($value);
            }
        }

        return $data;
    }

    /**
     * @param PaymentDataType $data
     * @return array<string>
     */
    public function paymentRedirectUrls(PaymentDataType $data): array
    {
        $order = wc_get_order($data->getOrder()->getId());
        return [
            'success' => $order->get_checkout_order_received_url(),
            'failed' => $order->get_view_order_url()
        ];
    }

    /**
     * @param PaymentDataType $data
     * @return PaymentDataType
     */
    public function beforePaymentStarted(PaymentDataType $data): PaymentDataType
    {
        try {
            if ($data->getParams()->get('instant')) {
                [$product, $quantity] = $this->getInstantProduct($data, false);

                $order = wc_create_order();

                // set order customer data
                if ($data->getUserId()) {
                    $userData = get_userdata($data->getUserId());
                    $order->set_customer_id($userData->ID);
                    // phpcs:disable
                    $order->set_billing_first_name($userData->first_name);
                    $order->set_billing_last_name($userData->last_name);
                    $order->set_billing_email($userData->user_email);
                    $order->set_billing_address_1($userData->billing_address_1); // @phpstan-ignore-line
                    $order->set_billing_city($userData->billing_city); // @phpstan-ignore-line
                    $order->set_billing_state($userData->billing_state); // @phpstan-ignore-line
                    $order->set_billing_postcode($userData->billing_postcode); // @phpstan-ignore-line
                    $order->set_billing_country($userData->billing_country); // @phpstan-ignore-line
                    $order->set_billing_phone($userData->billing_phone); // @phpstan-ignore-line
                    // phpcs:enable

                    $order->update_meta_data(
                        '_customer_user',
                        $data->getUserId() // @phpstan-ignore-line
                    );
                }

                // set order items
                $order->add_product($product, $quantity, [
                    'total' => ((float) $product->get_price() * $quantity),
                ]);

                // set order totals
                $order->calculate_totals();

                // set order currency
                $order->set_currency(get_woocommerce_currency());

                // payment method
                $order->set_payment_method(Gateway::ID);
                $order->set_payment_method_title('CryptoPay Instant');

                // save order
                $data->getOrder()->setId($order->save());

                $data->getDynamicData()->set('order', [
                    'id' => $data->getOrder()->getId(),
                ]);

                // the amount the payment was calculated for, as in init()
                $data->getOrder()->setAmount((float) $product->get_price() * $quantity)
                    ->setCurrency(get_woocommerce_currency());
            } else {
                // Set posted data
                $_POST = (array) $data->getDynamicData()->get('wcForm');

                if (!$data->getOrder()->getId()) {
                    // Without the order cp_init made (the payment app sends its id), the order is
                    // made from the checkout data in the buyer's WooCommerce session, which a REST
                    // request has not had since WooCommerce 11.1.
                    $postedData = WC()->session?->get('cp_posted_data');
                    if (!is_array($postedData)) {
                        throw new \Exception(esc_html__(
                            'Your checkout details were not found. Please reload the page and try again.',
                            'cryptopay'
                        ));
                    }
                    $postedData['account_password'] = $_POST['account_password'] ?? '';
                    $order = $this->checkout->createOrder($data->getUserId(), $postedData);
                    WC()->session->set('cp_posted_data', null);
                    $data->getOrder()->setId($order->get_id());
                    $data->getDynamicData()->set('order', [
                        'id' => $data->getOrder()->getId(),
                    ]);
                } else {
                    $order = $this->getPayableOrder($data);
                }

                // the real order total, never the one in the request
                $data->getOrder()->setAmount((float) $order->get_total())
                    ->setCurrency($order->get_currency());
            }
        } catch (\Exception $e) {
            Response::error($e->getMessage(), 'ORDER_CREATION_ERROR');
        }

        return $data;
    }

    /**
     * @param PaymentDataType $data
     * @return void
     */
    public function paymentFinished(PaymentDataType $data): void
    {
        if ($order = wc_get_order($data->getOrder()->getId())) {
            $order->update_meta_data(
                '_transaction_hash',
                $data->getHash()
            );

            $order->save();

            if ($data->getStatus()) {
                if ('wc-completed' == Helpers::getSetting('paymentCompleteOrderStatus')) {
                    $note = esc_html__('Your order is complete.', 'cryptopay');
                } else {
                    $note = esc_html__('Your order is processing.', 'cryptopay');
                }

                $order->payment_complete($data->getHash());
                $order->update_status(Helpers::getSetting('paymentCompleteOrderStatus'), $note);
            } else {
                $order->update_status(
                    'wc-failed',
                    esc_html__('Payment not verified via Blockchain!', 'cryptopay')
                );
            }
        }
    }
}
