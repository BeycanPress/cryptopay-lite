<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite;

// Classes
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\Services\Converter;
use BeycanPress\CryptoPayLite\Settings\Settings;
use BeycanPress\CryptoPayLite\Settings\EvmChains;
use MultipleChain\EvmChains\Models\Transaction;
use MultipleChain\EvmChains\Models\CoinTransaction;
use MultipleChain\EvmChains\Models\TokenTransaction;
use BeycanPress\CryptoPayLite\Models\OrderTransaction;
use BeycanPress\CryptoPayLite\Models\AbstractTransaction;
use MultipleChain\EvmChains\Provider as EvmChainsProvider;
use BeycanPress\CryptoPayLite\PluginHero\Helpers as PhHelpers;
// Types
use BeycanPress\CryptoPayLite\Types\Network\CurrencyType;
use BeycanPress\CryptoPayLite\Types\Network\NetworkType;
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;
// Exceptions
use BeycanPress\CryptoPayLite\Exceptions\IntegrationRegistryException;

class Helpers extends PhHelpers
{
    /**
     * Cookie holding the buyer's random token, which binds quotes to the browser.
     * @var string
     */
    private const BUYER_COOKIE = 'cpl_buyer';

    /**
     * Seconds a quote can be paid (two hours). The payment page keeps it alive.
     * @var int
     */
    private const QUOTE_LIFE = 7200;

    /**
     * Seconds an amount stays reserved after its quote lapsed or its record
     * was decided (three hours), so a late transfer of it predates any later
     * quote of it.
     * @var int
     */
    private const AMOUNT_COOL_DOWN = 10800;

    /**
     * Amounts of one network and currency one client (getClientKey()) may
     * hold at once: quoted, lapsed and cooling down, or held for a record. A
     * stablecoin price has 9999 amounts, so one client never holds one.
     * @var int
     */
    private const CLIENT_AMOUNTS = 200;

    /**
     * @var array<string>
     */
    private static array $integrations = [];

    /**
     * @param string $integration
     * @return void
     */
    public static function registerIntegration(string $integration): void
    {
        if (in_array($integration, self::$integrations)) {
            throw new IntegrationRegistryException(
                'This integration is already registered, please choose another name!'
            );
        }

        self::$integrations[] = $integration;
    }

    /**
     * @param string $integration
     * @return void
     */
    public static function checkIntegration(string $integration): void
    {
        if (!in_array($integration, self::$integrations)) {
            throw new IntegrationRegistryException(
                'This integration is not registered, please register first with the registerIntegration method!'
            );
        }
    }

    /**
     * @param string $modelClass
     * @return void
     */
    public static function registerModel(string $modelClass): void
    {
        if (class_exists($modelClass)) {
            $model = new $modelClass();
            if (!($model instanceof AbstractTransaction)) {
                throw new \Exception('Model must be an instance of AbstractTransaction');
            }

            Hook::addFilter('models', function (array $models) use ($model): array {
                /** @disregard */
                return array_merge($models, [
                    $model->addon => $model
                ]);
            });
        }
    }

    /**
     * @return int
     */
    public static function getCurrentUserId(): int
    {
        $user = wp_get_current_user();
        return $user->ID ?? 0;
    }

    /**
     * @return string|null
     */
    public static function getCurrentUserEmail(): ?string
    {
        $user = wp_get_current_user();
        return $user->user_email ?? null; // phpcs:ignore
    }

    /**
     * @param string $hash
     * @param string $addon
     * @return string
     */
    public static function getSingleTxLink(string $hash, string $addon): string
    {
        return sprintf(admin_url('admin.php?page=%s_%s_transactions&s=%s'), self::getProp('pluginKey'), $addon, $hash);
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function getSetting(string $key, mixed $default = null): mixed
    {
        return Settings::get($key, $default);
    }

    /**
     * @return array<string,AbstractTransaction>
     */
    public static function getModels(): array
    {
        return Hook::callFilter('models', [
            'woocommerce' => new OrderTransaction()
        ]);
    }

    /**
     * @param string $addon
     * @return string
     */
    public static function getMode(string $addon): string
    {
        $mode = self::getSetting('mode');
        $mode = $mode ? $mode : 'network';
        $mode = Hook::callFilter('mode', $mode);
        return Hook::callFilter('mode_' . $addon, $mode);
    }

    /**
     * @param string $addon
     * @return array<mixed>
     */
    public static function getTheme(string $addon): array
    {
        $themeLight = Helpers::getSetting('themeLight', [
            'text' => '#3d3d3d',
            'discount' => 'red',
            'border' => '#e2e4ec',
            'primary' => '#f5f7f9',
            'secondary' => '#888',
            'tertiary' => '#555',
            'background' => '#ffffff',
            'boxShadow' => 'rgba(0, 0, 0, 0.2)',
            'buttonColor' => '#fff',
            'buttonDisabled' => '#cccccc',
            'buttonBackground' => '#409eff',
            'buttonHoverBackground' => '#79bbff',
        ]);

        $themeDark = Helpers::getSetting('themeDark', [
            'text' => 'rgb(168, 174, 182)',
            'discount' => 'rgb(210, 58, 58)',
            'border' => 'rgb(5, 11, 19)',
            'primary' => 'rgb(20, 29, 32)',
            'secondary' => 'rgba(5, 11, 19, 0.8)',
            'tertiary' => 'rgb(3, 6, 11)',
            'background' => 'rgb(28, 34, 43)',
            'boxShadow' => 'rgba(255, 255, 255, 0.1)',
            'buttonColor' => '#fff',
            'buttonDisabled' => '#cccccc',
            'buttonBackground' => '#1da87c',
            'buttonHoverBackground' => '#116c4f',
        ]);

        $theme = [
            'mode' => Helpers::getSetting('themeMode', 'light'),
            'style' => [
                'light' => [
                    'text' => $themeLight['text'],
                    'discount' => $themeLight['discount'],
                    'border' => $themeLight['border'],
                    'primary' => $themeLight['primary'],
                    'secondary' => $themeLight['secondary'],
                    'tertiary' => $themeLight['tertiary'],
                    'background' => $themeLight['background'],
                    'boxShadow' => $themeLight['boxShadow'],
                    'button' => [
                        'color' => $themeLight['buttonColor'],
                        'disabled' => $themeLight['buttonDisabled'],
                        'background' => $themeLight['buttonBackground'],
                        'hoverBackground' => $themeLight['buttonHoverBackground']
                    ]
                ],
                'dark' => [
                    'text' => $themeDark['text'],
                    'discount' => $themeDark['discount'],
                    'border' => $themeDark['border'],
                    'primary' => $themeDark['primary'],
                    'secondary' => $themeDark['secondary'],
                    'tertiary' => $themeDark['tertiary'],
                    'background' => $themeDark['background'],
                    'boxShadow' => $themeDark['boxShadow'],
                    'button' => [
                        'color' => $themeDark['buttonColor'],
                        'disabled' => $themeDark['buttonDisabled'],
                        'background' => $themeDark['buttonBackground'],
                        'hoverBackground' => $themeDark['buttonHoverBackground']
                    ]
                ]
            ]
        ];

        return Hook::callFilter('theme_' . $addon, Hook::callFilter('theme', $theme));
    }

    /**
     * @param string $addon
     * @return AbstractTransaction|null
     */
    public static function getModelByAddon(string $addon): ?AbstractTransaction
    {
        return self::getModels()[$addon] ?? null;
    }

    /**
     * @param string $addon
     * @return string
     */
    public static function getTestnetStatus(): bool
    {
        return boolval(self::getSetting('testnet'));
    }

    /**
     * @param TransactionType $transaction
     * @return Provider
     */
    public static function getProvider(TransactionType $transaction): Provider
    {
        $provider = self::getProviders()[$transaction->getCode()] ?? null;

        if ($provider) {
            return new Provider($transaction, $provider);
        } else {
            throw new \Exception('Provider not found!');
        }
    }

    /**
     * @param string $code
     * @return boolean
     */
    public static function providerExists(string $code): bool
    {
        return isset(self::getProviders()[$code]);
    }

    /**
     * @return array<mixed>
     */
    public static function getProviders(): array
    {
        return Hook::callFilter('php_providers', [
            'evmchains' => [
                'transaction' => Transaction::class,
                'provider' => EvmChainsProvider::class,
                'coinTransaction' => CoinTransaction::class,
                'tokenTransaction' => TokenTransaction::class
            ]
        ]);
    }

    /**
     * @param NetworkType $network
     * @return string|null
     */
    public static function getWalletAddress(NetworkType $network): ?string
    {
        $walletAddress = self::getSetting($network->getCode() . 'WalletAddress') ?? null;
        return Hook::callFilter('wallet_address_' . $network->getCode(), $walletAddress);
    }

    /**
     * @param string $code
     * @return integer
     */
    public static function getBlockConfirmationCount(string $code): int
    {
        return self::getSetting($code . 'BlockConfirmationCount') ?? 0;
    }

    /**
     * @param PaymentDataType $data
     * @return string
     */
    public static function getReceiver(PaymentDataType $data): string
    {
        self::debug('Getting receiver address', 'INFO', $data->forDebug());

        $receiver = self::getWalletAddress($data->getNetwork());
        $receiver = Hook::callFilter('receiver', $receiver, $data);
        $receiver = Hook::callFilter('receiver_' . $data->getAddon(), $receiver, $data);
        return Hook::callFilter('receiver_' . $data->getNetwork()->getCode(), $receiver, $data);
    }

    /**
     * Finds the network a request names among the networks this site offers.
     * Only the code and the id are taken from the request; the RPC URL and the
     * currencies come from EvmChains, so a request can never point the
     * verifier at a node or a chain of its own.
     * @param NetworkType $network
     * @return NetworkType|null
     */
    public static function resolveNetwork(NetworkType $network): ?NetworkType
    {
        try {
            $code = $network->getCode();
        } catch (\Throwable $th) {
            return null;
        }

        if ('evmchains' !== $code || is_null($network->getId())) {
            return null;
        }

        return EvmChains::getActiveNetwork($network->getId());
    }

    /**
     * Finds the currency a request names among the currencies of a network
     * resolved by resolveNetwork(). A token is matched by its address, a coin
     * by its symbol.
     * @param NetworkType $network
     * @param CurrencyType $currency
     * @return CurrencyType|null
     */
    public static function resolveCurrency(NetworkType $network, CurrencyType $currency): ?CurrencyType
    {
        try {
            $symbol = strtoupper($currency->getSymbol());
        } catch (\Throwable $th) {
            return null;
        }

        $address = $currency->getAddress() ? strtolower($currency->getAddress()) : null;

        /** @var CurrencyType $siteCurrency */
        foreach ($network->getCurrencies()->all() as $siteCurrency) {
            $siteAddress = $siteCurrency->getAddress() ? strtolower($siteCurrency->getAddress()) : null;

            if ($siteAddress !== $address) {
                continue;
            }

            if (is_null($address) && strtoupper($siteCurrency->getSymbol()) !== $symbol) {
                continue;
            }

            $resolved = clone $siteCurrency;

            // Token decimals are not in the list. They are only used to display
            // amounts, so the value the wallet read is kept.
            $decimals = $currency->getDecimals();
            if (is_null($resolved->getDecimals()) && is_int($decimals) && $decimals >= 0 && $decimals <= 36) {
                $resolved->setDecimals($decimals);
            }

            return $resolved;
        }

        return null;
    }

    /**
     * Payment amounts are calculated on this server (init and currency
     * converter) and then travel through the browser. Each one becomes a quote
     * kept here for the buyer who asked for it: the browser holds only a random
     * token in an HttpOnly cookie, and create-transaction accepts a payment
     * amount only from a quote of that token, for the same order, network and
     * currency, once.
     *
     * The amount is the only thing that ties a transfer to a quote, so no two
     * live quotes on a network and currency share one: the random last digits
     * are drawn until a free amount is found. Nobody can hold a quote for the
     * amount another buyer is paying.
     *
     * The payment page asks again every 30 seconds. While the price has not
     * moved, the buyer keeps his quote for the order, network and currency (it
     * stays alive while the page is open, its time is kept), so one open page
     * does not reserve a new amount each time and use up a price point's
     * amounts. A new price replaces the quote and frees its amount.
     *
     * A quote that lapsed is not paid any more, but its amount stays reserved
     * for a cool-down: the buyer may still send it, and nobody else must hold
     * that amount when his transfer arrives.
     *
     * Every held amount counts against the client that drew it, so one client
     * cannot hold all the amounts of a price (CLIENT_AMOUNTS).
     * @param PaymentDataType $data the order's payment amount is the converted
     * amount, it is replaced with the quoted one
     * @return void
     */
    public static function issueQuote(PaymentDataType $data): void
    {
        $order = $data->getOrder();
        $base = self::toFixed((float) $order->getPaymentAmount(), 6);
        $dustRange = Converter::getDustRange($data);

        // Without an object cache every quote is four wp_options rows, and
        // anyone can ask for one, so quotes are limited per address. A refresh
        // counts too, as it keeps a quote alive.
        if (self::isRateLimited('cpl_quotes_', 60)) {
            throw new \Exception(esc_html__('Too many payment requests, please try again later.', 'cryptopay'));
        }

        $token = self::startBuyerSession();

        if (!$slot = self::getBuyerSlotKey($data, hash('sha256', $token))) {
            throw new \Exception(esc_html__('The payment amount could not be calculated.', 'cryptopay'));
        }

        $baseAmount = number_format($base, 6, '.', '');
        $current = get_transient($slot);
        $quote = is_string($current) ? get_transient($current) : false;

        // The slot holds the key of this buyer's quote; the amount may have been
        // freed and quoted to someone else since, so the quote names its slot.
        // A lapsed quote is left to its cool-down.
        if (is_array($quote) && ($quote['slot'] ?? null) === $slot && self::isLiveQuote($quote)) {
            if (($quote['base'] ?? null) === $baseAmount) {
                $quote['expiresAt'] = time() + self::QUOTE_LIFE;
                set_transient($current, $quote, self::QUOTE_LIFE + self::AMOUNT_COOL_DOWN);
                set_transient($slot, $current, self::QUOTE_LIFE);
                // the client's list may have ended before this quote's hold
                $ledger = $quote['held'] ?? null;
                if (is_string($ledger) && !in_array($current, (array) get_transient($ledger), true)) {
                    self::holdFor($ledger, $current);
                }
                $order->setPaymentAmount((float) $quote['paymentAmount']);
                return;
            }

            delete_transient($current);
        }

        if (!$ledger = self::getHeldListKey($data)) {
            throw new \Exception(esc_html__('The payment amount could not be calculated.', 'cryptopay'));
        }

        [$held, $stale] = self::getHeldAmounts($ledger);

        if (count($held) >= self::CLIENT_AMOUNTS) {
            throw new \Exception(esc_html__('Too many payment requests, please try again later.', 'cryptopay'));
        }

        for ($i = 0; $i < 20; $i++) {
            $amount = round($base + random_int(1, $dustRange) / 1000000, 6);
            $order->setPaymentAmount($amount);

            if (!$key = self::getQuoteKey($data)) {
                throw new \Exception(esc_html__('The payment amount could not be calculated.', 'cryptopay'));
            }

            if (false !== get_transient($key)) {
                continue;
            }

            set_transient($key, [
                'buyer' => hash('sha256', $token),
                'addon' => $data->getAddon(),
                'orderId' => $order->getId(),
                'orderAmount' => number_format($order->getAmount(), 8, '.', ''),
                'orderCurrency' => strtoupper($order->getCurrency()),
                'paymentAmount' => $amount,
                // a payment must be made after it
                'quotedAt' => time(),
                'expiresAt' => time() + self::QUOTE_LIFE,
                'slot' => $slot,
                'base' => $baseAmount,
                // the client's list of held amounts (getHeldAmounts)
                'held' => $ledger,
            ], self::QUOTE_LIFE + self::AMOUNT_COOL_DOWN);
            set_transient($slot, $key, self::QUOTE_LIFE);
            self::holdFor($ledger, $key, $stale);

            return;
        }

        throw new \Exception(esc_html__('Too many payment requests, please try again later.', 'cryptopay'));
    }

    /**
     * The quote the request's payment amount names, when it was handed out to
     * this browser for this order, network and currency.
     * @param PaymentDataType $data network, currency and order totals resolved
     * on this server
     * @return array<string,mixed>|null the quote, with its key
     */
    public static function getBuyerQuote(PaymentDataType $data): ?array
    {
        $key = self::getQuoteKey($data);
        $quote = $key ? get_transient($key) : false;
        $token = self::getBuyerToken();

        if (!is_array($quote) || is_null($token) || !self::isLiveQuote($quote)) {
            return null;
        }

        try {
            $order = $data->getOrder();

            if (
                !hash_equals((string) ($quote['buyer'] ?? ''), hash('sha256', $token)) ||
                ($quote['addon'] ?? null) !== $data->getAddon() ||
                ($quote['orderCurrency'] ?? null) !== strtoupper($order->getCurrency()) ||
                ($quote['orderAmount'] ?? null) !== number_format($order->getAmount(), 8, '.', '') ||
                (null !== ($quote['orderId'] ?? null) && (int) $quote['orderId'] !== (int) $order->getId()) ||
                !is_int($quote['quotedAt'] ?? null)
            ) {
                return null;
            }
        } catch (\Throwable $th) {
            return null;
        }

        return array_merge($quote, ['key' => $key]);
    }

    /**
     * Quotes made before they had an end are paid while they are kept.
     * @param array<string,mixed> $quote
     * @return bool
     */
    private static function isLiveQuote(array $quote): bool
    {
        return !is_int($quote['expiresAt'] ?? null) || $quote['expiresAt'] > time();
    }

    /**
     * A quote pays one transaction only. Its amount is not free again at once:
     * the same transfer can still arrive under another hash that no record
     * names (an EVM "speed up" sends it again with a higher fee). The amount
     * stays reserved for the record until it is decided, and a cool-down after
     * that, so such a transfer predates every later quote of the amount and
     * cannot pay one (Verifier: a payment is made after its quote).
     * @param string $key the quote's key
     * @param string $record the record that used it, as "<table>:<id>"
     * @param string|null $held the quote's list of its client's held amounts
     * @return void
     */
    public static function consumeQuote(string $key, string $record, ?string $held = null): void
    {
        // the verifier fails a record whose transaction is still not mined a day later
        set_transient($key, ['heldFor' => $record, 'held' => $held], DAY_IN_SECONDS + self::AMOUNT_COOL_DOWN);

        // still counted for the client that drew it
        if (is_string($held)) {
            self::holdFor($held, $key);
        }
    }

    /**
     * The record is decided: the amount it held stays reserved for the
     * cool-down only.
     * @param TransactionType $transaction
     * @param string $record the record, as "<table>:<id>"
     * @return void
     */
    public static function coolDownQuotedAmount(TransactionType $transaction, string $record): void
    {
        if (true !== $transaction->getParams()->get('amountVerified')) {
            return;
        }

        // the same key as the quote's (getQuoteKey)
        $key = 'cpl_amount_' . md5(self::getQuotedTransfer($transaction));
        $held = get_transient($key);

        if (is_array($held) && ($held['heldFor'] ?? null) === $record) {
            set_transient($key, $held, self::AMOUNT_COOL_DOWN);
        }
    }

    /**
     * Sends the buyer's token cookie (a new one if the browser has none) and
     * keeps the response out of shared caches, it is this buyer's quote.
     * @return string
     */
    private static function startBuyerSession(): string
    {
        $token = self::getBuyerToken() ?? bin2hex(random_bytes(16));

        if (headers_sent()) {
            throw new \Exception(esc_html__('The payment could not be started, please reload the page.', 'cryptopay'));
        }

        nocache_headers();
        setcookie(self::BUYER_COOKIE, $token, [
            'expires' => time() + DAY_IN_SECONDS,
            'path' => COOKIEPATH ? COOKIEPATH : '/',
            'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        $_COOKIE[self::BUYER_COOKIE] = $token;

        return $token;
    }

    /**
     * The browser of this request as quotes and records keep it: sha256 of its
     * token, null when it has none.
     * @return string|null
     */
    public static function getBuyerHash(): ?string
    {
        $token = self::getBuyerToken();
        return is_null($token) ? null : hash('sha256', $token);
    }

    /**
     * @return string|null
     */
    private static function getBuyerToken(): ?string
    {
        $token = $_COOKIE[self::BUYER_COOKIE] ?? null;
        return is_string($token) && preg_match('/^[0-9a-f]{32}\z/', $token) ? $token : null;
    }

    /**
     * Counts calls per client (see getClientKey()) in a fixed ten minute window.
     * @param string $bucket transient prefix of the counted action
     * @param int $max calls allowed in a window
     * @return bool true when this call is over the limit
     */
    public static function isRateLimited(string $bucket, int $max): bool
    {
        $key = $bucket . md5(self::getClientKey());
        $window = get_transient($key);
        $window = is_array($window) ? $window : ['count' => 0, 'start' => time()];

        if ($window['count'] >= $max) {
            return true;
        }

        $window['count']++;
        set_transient($key, $window, max(1, $window['start'] + 10 * MINUTE_IN_SECONDS - time()));

        return false;
    }

    /**
     * The client a request is counted for: REMOTE_ADDR only, a forwarded header
     * can be forged. An IPv6 address counts by its /64, the block one
     * subscriber usually gets whole; an IPv4 address written as IPv6 counts as
     * that IPv4 address.
     * @return string
     */
    public static function getClientKey(): string
    {
        $packed = @inet_pton(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')));

        if (false === $packed) {
            return 'unknown';
        }

        if (16 === strlen($packed)) {
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                return (string) inet_ntop(substr($packed, 12));
            }

            return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
        }

        return (string) inet_ntop($packed);
    }

    /**
     * One request at a time for an order's payment: create-transaction checks that the order has
     * no payment yet and then adds its record, and two requests at once would both pass the check.
     * A MySQL advisory lock: it needs no table, and the database drops it when the request ends.
     * @param string $addon
     * @param int $orderId
     * @param int $timeout seconds to wait for another request of the order
     * @return bool false when another request kept the order longer than that; true when the
     * order is locked, or when the database has no advisory locks
     */
    public static function lockOrder(string $addon, int $orderId, int $timeout = 10): bool
    {
        global $wpdb;

        $result = $wpdb->get_var($wpdb->prepare(
            'SELECT GET_LOCK(%s, %d)',
            self::getOrderLockName($addon, $orderId),
            $timeout
        ));

        if ('1' === (string) $result) {
            add_action('shutdown', fn () => self::unlockOrder($addon, $orderId));
        }

        // 1 = locked, 0 = another request kept it, null = no advisory locks
        return '0' !== (string) $result;
    }

    /**
     * @param string $addon
     * @param int $orderId
     * @return void
     */
    public static function unlockOrder(string $addon, int $orderId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::getOrderLockName($addon, $orderId)));
    }

    /**
     * Advisory locks are per database server: the name holds this site's database and table prefix.
     * @param string $addon
     * @param int $orderId
     * @return string
     */
    private static function getOrderLockName(string $addon, int $orderId): string
    {
        global $wpdb;

        return 'cpl_order_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . $addon . '|' . $orderId);
    }

    /**
     * Whether the transaction has already paid a record, in any addon's table.
     * @param string $hash
     * @return bool
     */
    public static function isUsedTransactionHash(string $hash): bool
    {
        if (!is_null(self::getUsedHashClaim($hash))) {
            return true;
        }

        foreach (self::getModels() as $model) {
            if ($model->findOneBy(['hash' => $hash, 'status' => Status::VERIFIED->getValue()])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A transaction pays one record only. The record claims its hash in a
     * ledger when the chain shows that the transaction pays it, not when the
     * record is made: whoever sees a transaction can post its hash for his own
     * order first, and that must not block the buyer. The ledger is kept apart
     * from the transaction tables, so deleting a record or dropping a table
     * does not free the hash, and it covers every addon's table.
     *
     * The transfer's amount was quoted to one buyer at a time, so only a record
     * with that quote can be paid. When the buyer's record took his quote, the
     * amount became free and may later be quoted to someone else for the same
     * transaction: of the records with the same quoted transfer, the earliest
     * quote wins.
     * @param TransactionType $transaction verified to pay its quote
     * @param AbstractTransaction $model the table of the record
     * @return bool|null true when this record holds the hash, false when another
     * record does or was quoted the transfer before it, null when the database
     * did not answer
     */
    public static function claimTransactionHash(TransactionType $transaction, AbstractTransaction $model): ?bool
    {
        global $wpdb;
        $hash = $transaction->getHash();
        $self = $model->tableName . ':' . $transaction->getId();
        $transfer = self::getQuotedTransfer($transaction);
        $quotedAt = $transaction->getParams()->get('quotedAt');
        $quotedAt = is_int($quotedAt) ? $quotedAt : PHP_INT_MAX;

        foreach (self::getModels() as $other) {
            foreach ($other->findBy(['hash' => $hash])->all() as $record) {
                $theirs = $record->getParams()->get('quotedAt');

                if (
                    $other->tableName . ':' . $record->getId() !== $self &&
                    true === $record->getParams()->get('amountVerified') &&
                    self::getQuotedTransfer($record) === $transfer &&
                    (is_int($theirs) ? $theirs : 0) <= $quotedAt
                ) {
                    return false;
                }
            }
        }

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::getUsedHashKey($hash),
            $self
        ));

        if (false === $inserted) {
            return null;
        }

        return 1 === $inserted || self::getUsedHashClaim($hash) === $self;
    }

    /**
     * The record that holds the hash, read from the database: a cached
     * "no such option" must not hide a claim made since.
     * @param string $hash
     * @return string|null
     */
    private static function getUsedHashClaim(string $hash): ?string
    {
        global $wpdb;
        $claim = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::getUsedHashKey($hash)
        ));

        return is_null($claim) ? null : (string) $claim;
    }

    /**
     * What a record's quote reserved: an amount on one network and currency.
     * @param TransactionType $transaction
     * @return string
     */
    private static function getQuotedTransfer(TransactionType $transaction): string
    {
        $order = $transaction->getOrder();
        $currency = $order->getPaymentCurrency();

        return implode('|', [
            $transaction->getNetwork()->getCode(),
            (string) $transaction->getNetwork()->getId(),
            strtoupper((string) $currency?->getSymbol()),
            strtolower((string) $currency?->getAddress()),
            number_format((float) $order->getPaymentAmount(), 6, '.', ''),
        ]);
    }

    /**
     * @param string $hash
     * @return string
     */
    private static function getUsedHashKey(string $hash): string
    {
        return 'cpl_used_tx_' . md5(strtolower(trim($hash)));
    }

    /**
     * One key per amount on a network and currency, whatever the order: the
     * amount is what identifies the transfer on the chain.
     * @param PaymentDataType $data
     * @return string|null
     */
    private static function getQuoteKey(PaymentDataType $data): ?string
    {
        try {
            $order = $data->getOrder();
            $network = $data->getNetwork();
            $currency = $order->getPaymentCurrency();

            if (is_null($currency) || !$order->getPaymentAmount()) {
                return null;
            }

            return 'cpl_amount_' . md5(implode('|', [
                $network->getCode(),
                (string) $network->getId(),
                strtoupper($currency->getSymbol()),
                strtolower((string) $currency->getAddress()),
                number_format($order->getPaymentAmount(), 6, '.', ''),
            ]));
        } catch (\Throwable $th) {
            return null;
        }
    }

    /**
     * Where the key of a buyer's live quote for one order (or checkout total),
     * network and currency is kept.
     * @param PaymentDataType $data
     * @param string $buyer sha256 of the buyer token
     * @return string|null
     */
    private static function getBuyerSlotKey(PaymentDataType $data, string $buyer): ?string
    {
        try {
            $order = $data->getOrder();
            $network = $data->getNetwork();
            $currency = $order->getPaymentCurrency();

            if (is_null($currency)) {
                return null;
            }

            return 'cpl_slot_' . md5(implode('|', [
                $buyer,
                $data->getAddon(),
                (string) $order->getId(),
                number_format($order->getAmount(), 8, '.', ''),
                strtoupper($order->getCurrency()),
                $network->getCode(),
                (string) $network->getId(),
                strtoupper($currency->getSymbol()),
                strtolower((string) $currency->getAddress()),
            ]));
        } catch (\Throwable $th) {
            return null;
        }
    }

    /**
     * Where the keys of the amounts this request's client drew on one network
     * and currency are listed.
     * @param PaymentDataType $data
     * @return string|null
     */
    private static function getHeldListKey(PaymentDataType $data): ?string
    {
        try {
            $network = $data->getNetwork();
            $currency = $data->getOrder()->getPaymentCurrency();

            if (is_null($currency)) {
                return null;
            }

            return 'cpl_held_' . md5(implode('|', [
                self::getClientKey(),
                $network->getCode(),
                (string) $network->getId(),
                strtoupper($currency->getSymbol()),
                strtolower((string) $currency->getAddress()),
            ]));
        } catch (\Throwable $th) {
            return null;
        }
    }

    /**
     * The listed amounts that are still reserved for the list's client (a
     * quote, lapsed or not, or a record's hold), and the listed ones that are
     * not any more (replaced, expired, or drawn by another client since).
     * @param string $ledger the list's key
     * @return array{0: array<string>, 1: array<string>}
     */
    private static function getHeldAmounts(string $ledger): array
    {
        $keys = get_transient($ledger);
        $keys = is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];

        // one query for all of them while transients are kept in wp_options
        if ($keys && !wp_using_ext_object_cache() && function_exists('wp_prime_option_caches')) {
            wp_prime_option_caches(array_merge(
                array_map(fn (string $key): string => '_transient_' . $key, $keys),
                array_map(fn (string $key): string => '_transient_timeout_' . $key, $keys)
            ));
        }

        $held = array_values(array_filter($keys, function (string $key) use ($ledger): bool {
            $hold = get_transient($key);
            return is_array($hold) && ($hold['held'] ?? null) === $ledger;
        }));

        return [$held, array_values(array_diff($keys, $held))];
    }

    /**
     * Lists an amount for the client that drew it. The list lasts as long as
     * the longest hold (a record's) from its last change.
     * @param string $ledger the list's key
     * @param string $key the amount's key
     * @param array<string> $stale listed keys to drop
     * @return void
     */
    private static function holdFor(string $ledger, string $key, array $stale = []): void
    {
        $keys = get_transient($ledger);
        $keys = array_diff(is_array($keys) ? $keys : [], $stale, [$key]);
        $keys[] = $key;
        set_transient($ledger, array_values($keys), DAY_IN_SECONDS + self::AMOUNT_COOL_DOWN);
    }

    /**
     * @param TransactionType $transaction
     * @return string
     */
    public static function getPaymentHtmlDetails(TransactionType $transaction): string
    {
        $order = $transaction->getOrder();
        $currency = $order->getPaymentCurrency();
        $amount = self::toString($order->getPaymentAmount(), $currency->getDecimals());

        if (Helpers::providerExists($transaction->getCode())) {
            $transactionUrl = (Helpers::getProvider($transaction))->transaction($transaction->getHash())->getUrl();
        } else {
            $transactionUrl = null;
        }

        // calculate real amount
        if ($order->getDiscountRate()) {
            $realAmount = self::fromPercent(
                $order->getPaymentAmount(),
                $order->getDiscountRate(),
                $currency->getDecimals()
            );
        } else {
            $realAmount = null;
        }

        // add styles
        self::addStyle('main.min.css');

        return self::view('details', compact(
            'order',
            'amount',
            'currency',
            'realAmount',
            'transaction',
            'transactionUrl',
        ));
    }

    /**
     * @param float $amount
     * @param float $percent
     * @param int $decimals
     * @return string
     */
    public static function fromPercent(float $amount, float $percent, int $decimals): string
    {
        return self::toString(self::toFixed($amount / (1 - ($percent / 100)), 6), $decimals);
    }

    /**
     * @param array<array<string,mixed>> $mainnetCurrencies
     * @param array<array<string,mixed>> $testnetCurrencies
     * @return array<CurrencyType>
     */
    public static function prepareCurrencies(array $mainnetCurrencies, array $testnetCurrencies = []): array
    {
        $currencies = [];

        if (self::getTestnetStatus()) {
            $currencies = array_merge($currencies, $testnetCurrencies);
        } else {
            foreach ($mainnetCurrencies as $currency) {
                if (isset($currency['active']) && '1' == $currency['active']) {
                    $address = trim($currency['address']);
                    $symbol = trim(strtoupper($currency['symbol']));
                    $imageUrl = sanitize_text_field($currency['image']);
                    $currencies[] = CurrencyType::fromArray(compact('address', 'symbol', 'imageUrl'));
                }
            }
        }

        return $currencies;
    }

    /**
     * @param string $networkName
     * @return void
     */
    public static function networkWillNotWorkMessage(string $networkName): void
    {
        // @phpcs:ignore
        self::adminNotice(str_replace('{networkName}', $networkName, esc_html__('You did not specify a wallet address in the "CryptoPay Lite {networkName} settings", {networkName} network will not work. Please specify a wallet address first.', 'cryptopay')), 'error');
    }
}
