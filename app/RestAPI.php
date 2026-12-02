<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite;

// Classes
use BeycanPress\CryptoPayLite\Payment;
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\Services\Verifier;
use BeycanPress\CryptoPayLite\Services\Converter;
use BeycanPress\CryptoPayLite\PluginHero\BaseAPI;
use BeycanPress\CryptoPayLite\PluginHero\Http\Request;
use BeycanPress\CryptoPayLite\PluginHero\Http\Response;
use BeycanPress\CryptoPayLite\Models\AbstractTransaction;
// Types
use BeycanPress\CryptoPayLite\Types\Order\OrderType;
use BeycanPress\CryptoPayLite\Types\Network\NetworkType;
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Data\DynamicDataType;
use BeycanPress\CryptoPayLite\Types\Transaction\ParamsType;
use BeycanPress\CryptoPayLite\Types\Transaction\AddressesType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;
use BeycanPress\CryptoPayLite\Types\Enums\PaymentDataProcess as Process;
// Exceptions
use BeycanPress\CryptoPayLite\Exceptions\InitializeException;

class RestAPI extends BaseAPI
{
    /**
     * @var string
     */
    private string $addon;

    /**
     * @var int
     */
    protected int $currentUserId;

    /**
     * @var Request
     */
    private Request $request;

    /**
     * @var PaymentDataType
     */
    private PaymentDataType $paymentData;

    /**
     * @return void
     */
    public function __construct()
    {
        $this->request = new Request();
        $this->currentUserId = $this->getVerifiedUserId();

        // set current user id for woocommerce process
        if ($this->currentUserId) {
            add_filter('woocommerce_checkout_customer_id', function () {
                wp_set_current_user($this->currentUserId);
                return $this->currentUserId;
            }, 11);
        }

        // create payment data
        $this->addMiddleware('cryptopay-lite', [$this, 'middleware']);

        $this->addRoutes([
            'cryptopay-lite' => [
                'init' => [
                    'callback' => 'initPayment',
                    'methods' => ['GET']
                ],
                'create-transaction' => [
                    'callback' => 'createTransaction',
                    'methods' => ['POST']
                ],
                'payment-finished' => [
                    'callback' => 'paymentFinished',
                    'methods' => ['POST']
                ],
                'set-reminder-email' => [
                    'callback' => 'setReminderEmail',
                    'methods' => ['POST']
                ],
                'currency-converter' => [
                    'callback' => 'currencyConverter',
                    'methods' => ['GET']
                ],
                'verify-pending-transactions' => [
                    'callback' => 'verifyPendingTransactions',
                    'methods' => ['GET', 'POST']
                ],
                'custom-endpoints' => [
                    'callback' => 'customEndpoint',
                    'methods' => ['GET', 'POST']
                ]
            ]
        ]);
    }

    /**
     * BaseAPI takes the user again at init.
     * @return void
     */
    public function init(): void
    {
        $this->currentUserId = $this->getVerifiedUserId();
    }

    /**
     * The logged-in user counts only with the REST nonce, as in WordPress
     * core. Without it, a request another site sends with the user's cookies
     * would act as that user.
     * @return int
     */
    private function getVerifiedUserId(): int
    {
        // phpcs:ignore
        $nonce = $_SERVER['HTTP_X_WP_NONCE'] ?? $_REQUEST['_wpnonce'] ?? '';
        $userId = Helpers::getCurrentUserId();

        if (!$userId || !is_string($nonce) || !wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), 'wp_rest')) {
            return 0;
        }

        return $userId;
    }

    /**
     * @param string $key
     * @return object
     */
    public function getObjectParam(string $key): object
    {
        return (object) $this->request->getParam($key);
    }

    /**
     * The PaymentDataType class is created to contain all the data to manage the payment process.
     * @see PaymentDataType
     * @param mixed $result
     * @param \WP_REST_Server $server
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public function middleware(mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed
    {
        // check if request is cryptopay
        if ($addon = $this->request->getParam('cp_addon')) {
            try {
                // check addon
                Helpers::checkIntegration($this->addon = $addon);
                $this->paymentData = new PaymentDataType($addon);
                $this->paymentData->setUserId($this->currentUserId);
                $this->paymentData->setHash($this->request->getParam('hash'));
                $this->paymentData->setOrder(
                    OrderType::fromObject($this->getObjectParam('order'))
                );
                $this->paymentData->setParams(
                    ParamsType::fromObject($this->getObjectParam('params'))
                );
                $this->paymentData->setNetwork(
                    NetworkType::fromObject($this->getObjectParam('network'))
                );
                $this->paymentData->setDynamicData(
                    DynamicDataType::fromObject($this->getObjectParam('dynamicData'))
                );

                if (!is_null($this->request->getParam('network'))) {
                    $this->resolveNetworkAndCurrency();
                }
            } catch (\Exception $e) {
                Helpers::debug($e->getMessage(), 'ERROR', $e);
                Response::error($e->getMessage(), 'INT100');
            }
        }

        return $result;
    }

    /**
     * The network and the payment currency in the request are replaced with the
     * ones this site offers. A request naming a network or a currency the site
     * does not offer is refused.
     * @return void
     */
    private function resolveNetworkAndCurrency(): void
    {
        $network = Helpers::resolveNetwork($this->paymentData->getNetwork());

        if (is_null($network)) {
            Response::error($this->getErrorMessage('NNF100'), 'NNF100');
        }

        $this->paymentData->setNetwork($network);

        $order = $this->paymentData->getOrder();

        if ($order->getPaymentCurrency()) {
            $currency = Helpers::resolveCurrency($network, $order->getPaymentCurrency());

            if (is_null($currency)) {
                Response::error($this->getErrorMessage('CNF100'), 'CNF100');
            }

            $order->setPaymentCurrency($currency);
        }
    }

    /**
     * When a network or currency is selected during the payment process,
     * this endpoint is used to obtain the payment amount,
     * payment address and parameters that the relevant network may need.
     * @return void
     */
    public function initPayment(): void
    {
        try {
            // The amount to pay is always calculated on this server, an amount
            // sent by the browser is never carried into the payment.
            $order = OrderType::fromArray($this->paymentData->getOrder()->toArray(exclude: ['paymentAmount']));

            $payment = new Payment($this->paymentData->getAddon());
            $payment->setUserId($this->currentUserId);
            $payment->setOrder($order);
            $payment->setParams($this->paymentData->getParams());
            $init = $payment->init($this->paymentData->getNetwork());
            Response::success(null, $init->prepareForJsSide());
        } catch (InitializeException $e) {
            Helpers::debug($e->getMessage(), 'ERROR', $e);
            Response::error($e->getMessage(), 'INT100');
        }
    }

    /**
     * When the user confirms the payment or a payment is captured with the QR process,
     * if a model has been created for the relevant addon, it is used to create transaction data.
     * @return void
     */
    public function createTransaction(): void
    {
        $this->paymentData->setProcess(Process::CREATE_TRANSACTION);

        if ($this->paymentData->getModel() instanceof AbstractTransaction) {
            // Every call can add a record (and, at checkout, an order), and
            // anyone can make one, so calls are limited per address. A buyer
            // needs one or two.
            if (Helpers::isRateLimited('cpl_creates_', 20)) {
                Response::error($this->getErrorMessage('TMR100'), 'TMR100');
            }

            // One spelling per transaction: lowercase, and \z because $ also
            // matches before a final newline, which the node then refuses and
            // the record is never decided.
            $this->paymentData->setHash(strtolower((string) $this->paymentData->getHash()));

            // check hash, network and currency (network and currency are resolved in the middleware)
            if (
                !preg_match('/^0x[0-9a-f]{64}\z/', (string) $this->paymentData->getHash()) ||
                is_null($this->request->getParam('network')) ||
                !$this->paymentData->getOrder()->getPaymentCurrency()
            ) {
                Response::badRequest($this->getErrorMessage('IDE100'), 'IDE100', ['redirect' => 'reload']);
            }

            // A transaction that has paid a record is refused. Other records
            // with this hash do not block this one: whoever saw the transaction
            // may have posted it for his own order first. The record it pays is
            // decided when it is verified (Helpers::claimTransactionHash).
            if (Helpers::isUsedTransactionHash($this->paymentData->getHash())) {
                Response::error($this->getErrorMessage('TAE101'), 'TAE101', ['redirect' => 'reload']);
            }

            // One request at a time for the order: the integration checks that it has no payment
            // yet (before_payment_started), and the record is added below; without the lock, two
            // requests at once would both pass the check.
            $lockedOrderId = (int) $this->paymentData->getOrder()->getId();
            if ($lockedOrderId && !Helpers::lockOrder($this->addon, $lockedOrderId)) {
                Response::error($this->getErrorMessage('TMR100'), 'TMR100');
            }

            Helpers::debug('Create transaction filters before', 'INFO', $this->paymentData->forDebug());

            // data customizer
            $this->paymentData = Hook::callFilter('edit_payment_data', $this->paymentData);
            $this->paymentData = Hook::callFilter('before_payment_started_' . $this->addon, $this->paymentData);

            Helpers::debug('Create transaction filters after', 'INFO', $this->paymentData->forDebug());

            // the same transaction twice for one order is a repeated request
            $orderId = $this->paymentData->getOrder()->getId();
            $hashAndOrder = ['hash' => $this->paymentData->getHash(), 'orderId' => $orderId];
            if ($orderId && $this->paymentData->getModel()->findOneBy($hashAndOrder)) {
                Response::error($this->getErrorMessage('TAE101'), 'TAE101', ['redirect' => 'reload']);
            }

            // The payment is already on-chain at this point, so the record is
            // always kept. But only an amount this server quoted to this
            // browser, for this order, network and currency, can ever complete
            // the order; anything else is recorded as failed. The flag is set
            // here only, whatever the request sent under the same name is
            // overwritten, and the amount and time come from the quote.
            $quote = Helpers::getBuyerQuote($this->paymentData);
            $amountVerified = !is_null($quote);
            $this->paymentData->getParams()->set('amountVerified', $amountVerified);
            $this->paymentData->getParams()->set('quotedAt', $quote['quotedAt'] ?? null);
            // the browser that made the record (isRecordOwner)
            $this->paymentData->getParams()->set('buyer', Helpers::getBuyerHash());

            if ($amountVerified) {
                $this->paymentData->getOrder()->setPaymentAmount((float) $quote['paymentAmount']);
            }

            if (!$amountVerified) {
                $this->paymentData->setStatus(false);
                $this->paymentData->getParams()->set('failedReason', $this->getErrorMessage('PAV100'));
                Helpers::debug('Payment amount not verified', 'ERROR', $this->paymentData->forDebug());
            }

            // get receiver address
            $receiver = Helpers::getReceiver($this->paymentData);

            $recordId = $this->paymentData->getModel()->insert([
                'userId' => $this->currentUserId,
                'updatedAt' => current_time('mysql'),
                'createdAt' => current_time('mysql'),
                'status' => $amountVerified ? Status::PROCESSING->getValue() : Status::FAILED->getValue(),
                'hash' => $this->paymentData->getHash(),
                'testnet' => Helpers::getTestnetStatus(),
                'orderId' => $this->paymentData->getOrder()->getId(),
                'code' => $this->paymentData->getNetwork()->getCode(),
                'order' => $this->paymentData->getOrder()->toJson(),
                'params' => $this->paymentData->getParams()->toJson(),
                'network' => $this->paymentData->getNetwork()->toJson(),
                'addresses' => (new AddressesType($receiver))->toJson(),
            ]);

            if ($this->paymentData->getModel()->getError()) {
                Helpers::debug('Create transaction error', 'INFO', [
                    'dbError' => $this->paymentData->getModel()->getError()
                ]);
                Response::error($this->paymentData->getModel()->getError(), 'INT100', ['redirect' => 'reload']);
            }

            if ($amountVerified) {
                Helpers::consumeQuote(
                    $quote['key'],
                    $this->paymentData->getModel()->tableName . ':' . $recordId,
                    is_string($quote['held'] ?? null) ? $quote['held'] : null
                );
            }

            if ($lockedOrderId) {
                Helpers::unlockOrder($this->addon, $lockedOrderId);
            }

            // let the integration mark its order as failed
            if (!$amountVerified) {
                Hook::callAction('payment_finished', $this->paymentData);
                Hook::callAction('payment_finished_' . $this->addon, $this->paymentData);

                $urls = Hook::callFilter('payment_redirect_urls_' . $this->addon, $this->paymentData);
                $redirect = is_array($urls) && isset($urls['failed']) ? $urls['failed'] : 'reload';

                Response::error($this->getErrorMessage('PAV100'), 'PAV100', ['redirect' => $redirect]);
            }

            Hook::callAction('payment_started', $this->paymentData);
            Hook::callAction('payment_started_' . $this->addon, $this->paymentData);

            $urls = Hook::callFilter('payment_redirect_urls_' . $this->addon, $this->paymentData);

            // set redirect urls to dynamic data
            $this->paymentData->getDynamicData()->set('redirectUrls', !is_object($urls) ? $urls : null);

            Response::success(esc_html__('Success'), $this->paymentData->getDynamicData()->all());
        }

        Response::error($this->getErrorMessage('MOD100'), 'MOD100', ['redirect' => 'reload']);
    }

    /**
     * If there is a model for the relevant addon and transaction data is created,
     * it is used to update the data after the payment transaction is completed.
     * The same process works in verifier.
     * @see Verifier
     * @return void
     */
    public function paymentFinished(): void
    {
        $this->paymentData->setProcess(Process::PAYMENT_FINISHED);

        if ($this->paymentData->getModel() instanceof AbstractTransaction) {
            // check hash
            if (!$this->paymentData->getHash()) {
                Response::badRequest($this->getErrorMessage('IDE100'), 'IDE100', ['redirect' => 'reload']);
            }

            // check transaction exists
            if (!$transaction = $this->getRequestTransaction()) {
                Response::error($this->getErrorMessage('TNF101'), 'TNF101', ['redirect' => 'reload']);
            }

            // A record is finished only once. A hash that has already been
            // decided cannot be sent again to complete another order.
            if (!in_array($transaction->getStatus(), [Status::PROCESSING, Status::PENDING], true)) {
                if (Status::VERIFIED === $transaction->getStatus()) {
                    $msg = esc_html__('Payment completed successfully', 'cryptopay');
                    $msg = Hook::callFilter('payment_success_message_' . $this->addon, $msg);
                    Response::success($msg, ['redirect' => 'reload']);
                }

                Response::error($this->getErrorMessage('PFE100'), 'PFE100', ['redirect' => 'reload']);
            }

            // Only what was recorded when the transaction was created counts:
            // the order, network and params sent with this request are ignored.
            $this->paymentData->setOrder($transaction->getOrder());
            $this->paymentData->setParams($transaction->getParams());
            $this->paymentData->setNetwork($transaction->getNetwork());
            $this->paymentData->setUserId($transaction->getUserId());

            $failedMessage = $this->getErrorMessage('PFE100');

            try {
                $this->paymentData->setStatus(
                    Verifier::verifyTransaction($transaction, $this->paymentData->getModel())
                );
            } catch (\Throwable $e) {
                $this->paymentData->setStatus(false);
                $failedMessage = sprintf($this->getErrorMessage('PFE101'), $e->getMessage());
                $this->paymentData->getParams()->set('failedReason', $failedMessage);
                Helpers::debug('Payment finished error', 'ERROR', $e);
            }

            Helpers::debug('Payment finished filters before', 'INFO', $this->paymentData->forDebug());

            // data customizer
            $this->paymentData = Hook::callFilter('edit_payment_data', $this->paymentData);
            $this->paymentData = Hook::callFilter('before_payment_finished_' . $this->addon, $this->paymentData);

            Helpers::debug('Payment finished filters after', 'INFO', $this->paymentData->forDebug());

            // Verifier::verifyTransaction() returns null when the blockchain has
            // not decided yet: the transaction is still pending, or the required
            // block confirmation count is not reached. That is not a failure.
            // Leave the record as it is so the verifier can finish the job, and
            // never mark a real payment as failed because of a timing race.
            if (is_null($this->paymentData->getStatus())) {
                Helpers::debug(
                    'Payment not confirmed yet, leaving transaction to the verifier',
                    'INFO',
                    $this->paymentData->forDebug()
                );

                $urls = Hook::callFilter('payment_redirect_urls_' . $this->addon, $this->paymentData);
                $redirect = is_array($urls) && isset($urls['failed']) ? $urls['failed'] : 'reload';

                // @phpcs:ignore
                $msg = esc_html__('Your payment has been received and is waiting for blockchain confirmation. Your order will be updated automatically once it is confirmed.', 'cryptopay');
                $msg = Hook::callFilter('payment_awaiting_message_' . $this->addon, $msg);

                Response::success($msg, ['redirect' => $redirect]);
            }

            // update transaction
            $this->paymentData->getModel()->updateWithPaymentData($this->paymentData, $transaction);

            Hook::callAction('payment_finished', $this->paymentData);
            Hook::callAction('payment_finished_' . $this->addon, $this->paymentData);

            // get redirect urls
            $urls = Hook::callFilter('payment_redirect_urls_' . $this->addon, $this->paymentData);

            if (is_object($urls) || is_array($urls) && !isset($urls['success']) && !isset($urls['failed'])) {
                Response::badRequest($this->getErrorMessage('PFE102'), 'PFE102', ['redirect' => 'reload']);
            }

            if ($this->paymentData->getStatus()) {
                $msg = esc_html__('Payment completed successfully', 'cryptopay');
                $msg = Hook::callFilter('payment_success_message_' . $this->addon, $msg);
                Response::success($msg, ['redirect' => $urls['success']]);
            } else {
                $msg = Hook::callFilter('payment_failed_message_' . $this->addon, $failedMessage);
                Response::error($msg, 'PFE100', ['redirect' => $urls['failed']]);
            }
        }

        Response::error($this->getErrorMessage('MOD100'), 'MOD100', ['redirect' => 'reload']);
    }

    /**
     * The user creates a reminder email without waiting for the payment to be completed.
     * @return void
     */
    public function setReminderEmail(): void
    {
        $email = sanitize_email((string) $this->request->getParam('email'));

        if (!is_email($email)) {
            Response::error(esc_html__('Please enter a valid email!', 'cryptopay'), 'GNR101');
        }

        if (!$this->paymentData->getModel() instanceof AbstractTransaction) {
            Response::error($this->getErrorMessage('MOD100'), 'MOD100');
        }

        // only a payment still waiting for the blockchain can get a reminder
        $transaction = $this->getRequestTransaction();

        if (!$transaction || !in_array($transaction->getStatus(), [Status::PROCESSING, Status::PENDING], true)) {
            Response::error($this->getErrorMessage('TNF101'), 'TNF101');
        }

        Helpers::debug('Added reminder email', 'INFO', [
            'email' => $email
        ]);

        $this->paymentData->getModel()->update([
            'reminderEmail' => $email,
            'updatedAt' => current_time('mysql'),
            'status' => Status::PENDING->getValue()
        ], [
            'id' => $transaction->getId()
        ]);

        Response::success(esc_html__("Reminder email set successfully!", 'cryptopay'));
    }

    /**
     * The record of the request's hash that the requester owns. Several
     * records may carry one hash, so the request's order picks among them:
     * the payment page sends the order it pays, or the one that
     * create-transaction made for it; else the newest one.
     * @return TransactionType|null
     */
    private function getRequestTransaction(): ?TransactionType
    {
        $orderId = $this->paymentData->getOrder()->getId() ?: $this->paymentData->getDynamicData()->get('order.id');
        $orderId = is_numeric($orderId) ? (int) $orderId : null;
        $newest = null;

        $transactions = $this->paymentData->getModel()->findBy(
            ['hash' => (string) $this->paymentData->getHash()],
            ['id', 'DESC']
        )->all();

        foreach ($transactions as $transaction) {
            if (!$this->isRecordOwner($transaction)) {
                continue;
            }

            if ($orderId && $transaction->getOrderId() === $orderId) {
                return $transaction;
            }

            $newest ??= $transaction;
        }

        return $newest;
    }

    /**
     * A hash is public on the chain, so knowing it does not make a record
     * yours: only its owner may finish it (the answer carries the order's
     * links, the order-received URL holds the order key) or set its reminder
     * e-mail. The owner is the browser that made the record, the logged-in
     * customer who made it (WooCommerce lets only an order's customer pay
     * it), or an administrator.
     * @param TransactionType $transaction
     * @return bool
     */
    private function isRecordOwner(TransactionType $transaction): bool
    {
        $buyer = $transaction->getParams()->get('buyer');
        $requester = Helpers::getBuyerHash();

        if (is_string($buyer) && !is_null($requester) && hash_equals($buyer, $requester)) {
            return true;
        }

        return $this->currentUserId > 0 && (
            $transaction->getUserId() === $this->currentUserId || user_can($this->currentUserId, 'manage_options')
        );
    }

    /**
     * Currency converter process
     * @see Converter
     * @return void
     */
    public function currencyConverter(): void
    {
        try {
            Helpers::debug('Currency converting', 'INFO', $this->paymentData->forDebug());
            $paymentAmount = Converter::convert($this->paymentData);
            $this->paymentData->getOrder()->setPaymentAmount($paymentAmount);
            Helpers::issueQuote($this->paymentData);
            Response::success(null, $this->paymentData->getOrder()->getPaymentAmount());
        } catch (\Exception $e) {
            Helpers::debug($e->getMessage(), 'ERROR', $e);
            Response::error($this->getErrorMessage('CCE101'), 'CCE101');
        }
    }


    /**
     * Verify pending transactions endpoint
     * @return void
     */
    public function verifyPendingTransactions(): void
    {
        if ('wp' == Helpers::getSetting('cronType')) {
            Response::error(esc_html__('Please disable WP Cron from settings!', 'cryptopay'), 'ERR');
        }

        // Every run queries the blockchain for each waiting record, so only the
        // server cron (with the secret defined in wp-config.php) or an admin
        // may start one.
        $secret = defined('CRYPTOPAY_LITE_CRON_SECRET') ? (string) CRYPTOPAY_LITE_CRON_SECRET : '';
        $sent = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_CRYPTOPAY_LITE_CRON_SECRET'] ?? ''));

        if (!('' !== $secret && hash_equals($secret, $sent)) && !current_user_can('manage_options')) {
            Response::forbidden(esc_html__('You are not allowed to do this!', 'cryptopay'), 'ERR');
        }

        try {
            $models = Helpers::getModels();

            Helpers::debug('Starting verify pending transactions on RestAPI', 'INFO', [
                'models' => array_keys($models)
            ]);

            foreach ($models as $model) {
                Verifier::verifyPendingTransactions($model);
            }
        } catch (\Throwable $th) {
            Helpers::debug($th->getMessage(), 'ERROR', $th);
            Response::error($th->getMessage(), 'ERR');
        }

        Response::success();
    }

    /**
     * Developers can set custom endpoints for their addons.
     * @return void
     */
    public function customEndpoint(): void
    {
        $endpoint = $this->request->getParam('endpoint');

        if (!$endpoint) {
            Response::error($this->getErrorMessage('CEE100'), 'CEE100');
        }

        Hook::callAction('custom_endpoint_' . $endpoint, $this->request, $this->paymentData);
    }

    /**
     * Get error message by code
     * @param string $code
     * @return string
     */
    private function getErrorMessage(string $code): string
    {
        $errorMap = [
            'INT100' => esc_html__('Internal error!', 'cryptopay'),
            'MOD100' => esc_html__('Model not found!', 'cryptopay'),
            'CEE100' => esc_html__('Endpoint not found!', 'cryptopay'),
            'IDE100' => esc_html__('Please enter a valid data.', 'cryptopay'),
            'TAE101' => esc_html__('Transaction already exists!', 'cryptopay'),
            'TNF101' => esc_html__('Transaction record not found!', 'cryptopay'),
            'PFE100' => esc_html__('Payment not verified via Blockchain', 'cryptopay'),
            'PFE101' => esc_html__('Payment not verified via Blockchain - Because reason: %s', 'cryptopay'),
            'PFE102' => esc_html__('Redirect links cannot found!', 'cryptopay'),
            'NNF100' => esc_html__('This network is not available!', 'cryptopay'),
            'CNF100' => esc_html__('This currency is not available on the selected network!', 'cryptopay'),
            'TMR100' => esc_html__('Too many payment requests, please try again later.', 'cryptopay'),
            // @phpcs:ignore
            'PAV100' => esc_html__('The payment amount could not be verified, so your order was not completed. Please contact the site administrator with your transaction hash.', 'cryptopay'),
            // @phpcs:ignore
            'CCE101' => esc_html__('There was a problem converting currency! Make sure your currency value is available in the relevant API or you define a custom value for your currency.', 'cryptopay'),
        ];

        return $errorMap[$code] ?? esc_html__('An unknown error occurred!', 'cryptopay');
    }
}
