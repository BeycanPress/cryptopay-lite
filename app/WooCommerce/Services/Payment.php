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
use BeycanPress\CryptoPayLite\Types\Enums\PaymentDataProcess as Process;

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
        add_action('woocommerce_checkout_process', [$this, 'excludeOwnCouponHolds']);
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

        // the transaction create-transaction records: sent again, it is a repeated request (TAE101);
        // a quote (init, cp_init) records none, whatever hash its request names
        $hash = Process::CREATE_TRANSACTION === $data->getProcess() ? (string) $data->getHash() : '';

        if (self::hasPayment($order, $hash)) {
            throw new \Exception(esc_html__(
                'A payment for this order is already being verified. Please wait until it is confirmed.',
                'cryptopay'
            ));
        }

        if (!self::holdsCoupons($order)) {
            throw new \Exception(esc_html__(
                'A coupon of this order has reached its usage limit meanwhile. Please place the order again.',
                'cryptopay'
            ));
        }

        return $order;
    }

    /**
     * The checkout (the classic one, or the checkout block's Store API) makes the order hold each of its
     * coupons that has a usage limit (WooCommerce's coupon holds) until the order records the use: when
     * it is paid, or, for the checkout block's order, when it becomes pending. But WooCommerce releases
     * the holds, and gives a recorded use back, when the order fails, and a hold expires
     * (woocommerce_hold_stock_minutes), while the order keeps its coupons and its discounted total:
     * another order could take a coupon's last use meanwhile. So an order of either checkout whose use
     * is not recorded is quoted and paid only while it holds each such coupon, unexpired, or holds it
     * again now with WooCommerce's own atomic hold, which counts every other order's uses and holds.
     * WooCommerce records the use of a failed order that becomes pending again without checking the
     * limits, so the gateway checks this before it makes an order pending (Gateway::process_payment()).
     * @param \WC_Order $order
     * @return bool false when a coupon's last use is taken
     */
    public static function holdsCoupons(\WC_Order $order): bool
    {
        $orderStore = $order->get_data_store();

        if (
            !in_array($order->get_created_via(), ['checkout', 'store-api'], true) || !$order->get_coupon_codes() ||
            $orderStore->get_recorded_coupon_usage_counts($order)
        ) {
            return true;
        }

        $held = $orderStore->get_coupon_held_keys($order);
        $held = is_array($held) ? $held : [];
        $heldForUsers = $orderStore->get_coupon_held_keys_for_users($order);
        $heldForUsers = is_array($heldForUsers) ? $heldForUsers : [];
        // the customer WooCommerce records the use for: the account, or the billing e-mail address
        $email = strtolower(sanitize_email($order->get_billing_email()));
        $alias = $order->get_customer_id() ? (string) $order->get_customer_id() : $email;
        $aliases = null;
        $taken = false;

        try {
            foreach ($order->get_coupon_codes() as $code) {
                $coupon = new \WC_Coupon($code);
                $id = $coupon->get_id();
                $store = $coupon->get_data_store();

                if (!$id || !$store) {
                    continue;
                }

                // null: WooCommerce holds nothing for it (no limit, or a hold time of 0)
                if (0 < $coupon->get_usage_limit() && !CouponDataStore::countHolds($id, $held[$id] ?? null)) {
                    $key = $store->check_and_hold_coupon($coupon);
                    if (null !== $key && !is_string($key)) {
                        return false;
                    }
                    if (is_string($key)) {
                        $held[$id] = $key;
                        $taken = true;
                    }
                }

                if (
                    0 < $coupon->get_usage_limit_per_user() &&
                    !CouponDataStore::countHolds($id, $heldForUsers[$id] ?? null, [$alias])
                ) {
                    $aliases ??= self::customerAliases($order, $email);
                    $couponAliases = $store->has_callable('add_recorded_user_ids_to_aliases')
                        ? $store->add_recorded_user_ids_to_aliases($coupon, $aliases) : $aliases;
                    $key = $store->check_and_hold_coupon_for_user($coupon, $couponAliases, $alias);
                    if (null !== $key && !is_string($key)) {
                        return false;
                    }
                    if (is_string($key)) {
                        $heldForUsers[$id] = $key;
                        $taken = true;
                    }
                }
            }
        } finally {
            // the holds taken here are the order's, also when a later coupon is refused
            if ($taken) {
                $orderStore->set_coupon_held_keys($order, $held, $heldForUsers);
                $order->save_meta_data();
            }
        }

        return true;
    }

    /**
     * The user IDs and e-mail addresses whose uses and holds of a coupon count for the order's customer, as
     * WooCommerce's checkout counts them when it holds a coupon (WC_Abstract_Order::hold_applied_coupons()), with
     * the order's customer in place of the visitor: the billing address, the account and its address, the
     * accounts of those addresses, and the accounts whose billing address is one of them.
     * @param \WC_Order $order
     * @param string $email the order's billing e-mail address, sanitized
     * @return array<string>
     */
    private static function customerAliases(\WC_Order $order, string $email): array
    {
        $emails = [$email];
        $userIds = [];

        if ($order->get_customer_id()) {
            $userIds[] = $order->get_customer_id();
            $customer = get_userdata($order->get_customer_id());
            $emails[] = $customer ? strtolower(sanitize_email($customer->user_email)) : '';
        }

        $emails = array_values(array_unique(array_filter($emails)));

        foreach ($emails as $address) {
            $user = get_user_by('email', $address);
            if ($user) {
                $userIds[] = $user->ID;
            }
        }

        if ($emails) {
            $userIds = array_merge($userIds, get_users([
                'fields' => 'ID',
                'meta_query' => [['key' => 'billing_email', 'value' => $emails, 'compare' => 'IN']],
            ]));
        }

        return array_merge(array_map('strval', array_unique(array_map('intval', $userIds))), $emails);
    }

    /**
     * A payment of the order that is waiting for the blockchain (processing, or
     * pending with a reminder e-mail) or was verified: the order is not quoted
     * or paid again meanwhile. create-transaction cannot empty the cart (Lite's
     * routes have no WooCommerce session since WooCommerce 11.1), so a cp_init
     * with the same cart gives this order back. The same transaction sent again
     * is not counted: create-transaction answers it as a repeated request.
     * @param \WC_Order $order
     * @param string $hash the transaction of a create-transaction request, empty otherwise
     * @return bool
     */
    public static function hasPayment(\WC_Order $order, string $hash = ''): bool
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
     * WooCommerce counts the coupons that order holds as used: checking the cart again would remove a
     * coupon whose last use the buyer's own order holds, or quote the cart without its discount. So
     * while the cart is still that order's (Checkout::resumes(): the same items and total, pending or
     * failed), the cart's coupon checks in this request leave out that order's own holds
     * (CouponDataStore), as WooCommerce leaves out its held stock. The holds are never released:
     * another buyer's checks and every new hold count them, so no other order can take a use the
     * buyer's order holds, also not while this request runs. If this request makes a new order after
     * all (the posted address changes the total), WooCommerce's hold for it fails while the old order
     * holds the coupon's last use.
     * @return void
     */
    public function excludeOwnCouponHolds(): void
    {
        if (
            !wp_doing_ajax() || 'true' !== ($_POST['cp_init'] ?? 'false') ||
            Gateway::ID !== ($_POST['payment_method'] ?? '') ||
            'checkout' !== Helpers::getSetting('paymentReceivingArea')
        ) {
            return;
        }

        $order = wc_get_order(absint(WC()->session->get('order_awaiting_payment')));

        if (
            $order instanceof \WC_Order &&
            Gateway::ID === $order->get_payment_method() &&
            $this->checkout->resumes($order)
        ) {
            // only WooCommerce's own store: another plugin's store is left as it is
            add_filter('woocommerce_coupon_data_store', static function (mixed $store) use ($order): mixed {
                return 'WC_Coupon_Data_Store_CPT' === $store ? new CouponDataStore($order) : $store;
            }, PHP_INT_MAX);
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
