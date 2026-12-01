<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\Services;

// Classes
use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\Provider;
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\Models\AbstractTransaction;
use MultipleChain\Utils\Number;
use phpseclib\Math\BigInteger;
use MultipleChain\EvmChains\Assets\Token;
// Types
use MultipleChain\Enums\AssetDirection;
use MultipleChain\Enums\TransactionStatus;
use MultipleChain\Interfaces\Models\TokenTransactionInterface;
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Network\NetworkType;
use BeycanPress\CryptoPayLite\Types\Network\CurrencyType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;
use BeycanPress\CryptoPayLite\Types\Enums\PaymentDataProcess as Process;

class Verifier
{
    /**
     * Topic of the ERC-20 Transfer(address,address,uint256) event.
     * @var string
     */
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    /**
     * @var int
     */
    private const RECORDS_PER_RUN = 25;

    /**
     * @return void
     */
    public function __construct()
    {
        // Cron & Transaction Page
        add_action('cryptopay_lite_cron_job', [$this, 'verifyAllPendingTransactions']);
        Hook::addAction('transaction_page', [$this, 'verifyAllPendingTransactions'], 10, 2);

        // WooCommerce
        add_action('woocommerce_view_order', [$this, 'wcVerifyPendingTransactions'], 4);
        add_action('woocommerce_before_account_orders', [$this, 'wcVerifyPendingTransactions'], 4);
        add_action('woocommerce_thankyou_cryptopay_lite', [$this, 'wcVerifyPendingTransactions'], 1);
    }

    /**
     * @return void
     */
    public function verifyAllPendingTransactions(): void
    {
        try {
            $models = Helpers::getModels();

            Helpers::debug('Starting verify pending transactions on Verifier', 'INFO', [
                'models' => array_keys($models)
            ]);

            foreach ($models as $model) {
                self::verifyPendingTransactions($model);
            }
        } catch (\Throwable $e) {
            Helpers::debug($e->getMessage(), 'ERROR', $e);
        }
    }

    /**
     * @return void
     */
    public function wcVerifyPendingTransactions(): void
    {
        if (Helpers::getSetting('backendConfirmation') && !is_checkout()) {
            Helpers::debug('Starting verify pending transactions on Verifier for WC', 'INFO');
            self::verifyPendingTransactions(Helpers::getModelByAddon('woocommerce'), get_current_user_id());
        }
    }

    /**
     * @param TransactionType $transaction
     * @param AbstractTransaction $model the table of the record
     * @return bool|null
     */
    public static function verifyTransaction(TransactionType $transaction, AbstractTransaction $model): ?bool
    {
        Helpers::debug('Verifying transaction...', 'INFO', $transaction->forDebug());

        // Set only by create-transaction when the amount is one this server
        // calculated. Records without it (forged ones, or ones created before
        // this check existed) are never completed automatically.
        if (true !== $transaction->getParams()->get('amountVerified')) {
            throw new \Exception(
                'The payment amount was not verified by the server, check this transaction manually.'
            );
        }

        // The stored network and currency came from the browser. Verify against
        // the site's own network (its RPC URL) and the site's own currency.
        if (!$network = Helpers::resolveNetwork($transaction->getNetwork())) {
            throw new \Exception('The network of this transaction is not active on this site.');
        }

        $transaction->setNetwork($network);

        $order = $transaction->getOrder();
        $amount = $order->getPaymentAmount();
        $paymentCurrency = $order->getPaymentCurrency();

        if (!$paymentCurrency || !$currency = Helpers::resolveCurrency($network, $paymentCurrency)) {
            throw new \Exception('The currency of this transaction is not active on this network.');
        }

        $transactionHash = $transaction->getHash();
        $provider = Helpers::getProvider($transaction);
        $receiver = $transaction->getAddresses()->getReceiver();

        $receiver = $transaction->getAddresses()->getReceiver();

        // Set by create-transaction; records created before it existed have none.
        $quotedAt = $transaction->getParams()->get('quotedAt');
        $quotedAt = is_int($quotedAt) ? $quotedAt : null;

        // seconds since the record was created
        $age = strtotime(current_time('mysql')) - $transaction->getCreatedAt()->getTimestamp();

        try {
            $paid = self::verifyOnChain(
                $provider,
                $transactionHash,
                $currency,
                $receiver,
                $amount,
                $network,
                $quotedAt,
                $age
            );
        } catch (\Throwable $th) {
            // A timeout, a rate limit or any other failure to reach the node is
            // not an answer from the chain. The record stays as it is and the
            // verifier tries again: only the chain can fail a payment.
            Helpers::debug('Blockchain query failed, will try again', 'ERROR', $th);
            return null;
        }

        if (true !== $paid) {
            return $paid;
        }

        // Other records may carry this hash; the transaction pays one of them.
        $claimed = Helpers::claimTransactionHash($transaction, $model);

        if (false === $claimed) {
            throw new \Exception(
                'This transaction pays another payment record (verified first or quoted earlier), check it manually.'
            );
        }

        return $claimed;
    }

    /**
     * @param Provider $provider
     * @param string $transactionHash
     * @param CurrencyType $currency
     * @param string $receiver
     * @param float $amount
     * @param NetworkType $network
     * @param int|null $quotedAt
     * @param int $age seconds since the record was created
     * @return bool|null
     */
    private static function verifyOnChain(
        Provider $provider,
        string $transactionHash,
        CurrencyType $currency,
        string $receiver,
        float $amount,
        NetworkType $network,
        ?int $quotedAt,
        int $age
    ): ?bool {
        if ($currency->getAddress()) {
            $transaction = $provider->tokenTransaction($transactionHash);
        } else {
            $transaction = $provider->coinTransaction($transactionHash);
        }

        $status = $transaction->getStatus();

        // Not mined a day after it was recorded: dropped. Unknown to the node
        // an hour after it was recorded: made up, a real transaction is sent
        // before its hash reaches this site. Either way it leaves the queue,
        // so made-up hashes cannot crowd out real payments for a day each.
        if (TransactionStatus::PENDING == $status) {
            if ($age > DAY_IN_SECONDS) {
                return false;
            }

            if ($age > HOUR_IN_SECONDS && !self::isKnownToNode($provider, $transactionHash)) {
                return false;
            }

            return null;
        }

        // A reverted transaction is mined too, but nothing moved.
        if (TransactionStatus::CONFIRMED !== $status) {
            return false;
        }

        if ($transaction instanceof TokenTransactionInterface) {
            // The EVM token transfer check does not look at which token moved, so
            // a transfer of any token with the same amount would pass without this.
            if (strtolower($transaction->getAddress()) !== strtolower((string) $currency->getAddress())) {
                return false;
            }

            // The call data only says what was asked for: approve() has the same
            // arguments as transfer(). Only the Transfer events the token itself
            // emitted to the receiver show what moved.
            $received = self::getReceivedTokenAmount($transaction, (string) $currency->getAddress(), $receiver);

            if ($received != $amount) {
                return false;
            }
        } else {
            $verificationStatus = $transaction->verifyTransfer(
                AssetDirection::INCOMING,
                $receiver,
                $amount
            );

            if (TransactionStatus::CONFIRMED !== $verificationStatus) {
                return false;
            }
        }

        // The payment must be made after the quote it pays (a minute is allowed
        // for clock drift). An older transfer of the same amount, paid for
        // another order or sent directly, cannot be claimed for this one.
        if (!is_null($quotedAt) && $transaction->getBlockTimestamp() < $quotedAt - 60) {
            return false;
        }

        $confirmationCount = Helpers::getBlockConfirmationCount($network->getCode());
        if ($confirmationCount > 0) {
            $blockConfirmations = $transaction->getBlockConfirmationCount();
            if ($blockConfirmations >= $confirmationCount) {
                return true;
            }

            return null;
        }

        return true;
    }

    /**
     * Whether the node has the transaction at all, mined or still waiting.
     * @param Provider $provider
     * @param string $transactionHash
     * @return bool
     */
    private static function isKnownToNode(Provider $provider, string $transactionHash): bool
    {
        // @phpstan-ignore-next-line the EVM provider has web3
        return !empty($provider->instance->web3->getTransaction($transactionHash));
    }

    /**
     * Sums the Transfer events the token contract emitted to the receiver in
     * the receipt of a successful transaction.
     * @param TokenTransactionInterface $transaction
     * @param string $token
     * @param string $receiver
     * @return float
     */
    private static function getReceivedTokenAmount(
        TokenTransactionInterface $transaction,
        string $token,
        string $receiver
    ): float {
        $total = new BigInteger(0);
        $logs = $transaction->getData()?->receipt?->logs ?? [];

        foreach ((array) $logs as $log) {
            $log = (object) $log;
            $topics = array_map('strtolower', array_map('strval', (array) ($log->topics ?? [])));
            $data = strtolower((string) ($log->data ?? ''));

            if (
                strtolower((string) ($log->address ?? '')) !== strtolower($token) ||
                3 !== count($topics) ||
                self::TRANSFER_TOPIC !== $topics[0] ||
                !preg_match('/^0x0{24}[0-9a-f]{40}$/', $topics[2]) ||
                '0x' . substr($topics[2], -40) !== strtolower($receiver) ||
                !preg_match('/^0x[0-9a-f]{64}$/', $data)
            ) {
                continue;
            }

            $total = $total->add(new BigInteger(substr($data, 2), 16));
        }

        if ($total->equals(new BigInteger(0))) {
            return 0.0;
        }

        $decimals = (new Token($token))->getDecimals();

        return (new Number('0x' . $total->toHex(), $decimals))->toFloat();
    }

    /**
     * @param AbstractTransaction $model
     * @param int $userId
     * @param string $code
     * @return void
     */
    public static function verifyPendingTransactions(
        AbstractTransaction $model,
        int $userId = 0,
        string $code = 'all'
    ): void {
        // Records are created as "processing" and only the reminder e-mail
        // endpoint moves them to "pending", so both have to be verified, or a
        // buyer who closed the tab without a reminder is never verified. Old
        // records are left out so the work stays bounded.
        $params = [
            ['status', 'IN', [
                Status::PENDING->getValue(),
                Status::PROCESSING->getValue(),
            ]],
            ['createdAt', '>', date(
                'Y-m-d H:i:s',
                strtotime(current_time('mysql')) - (14 * DAY_IN_SECONDS)
            )],
        ];

        if (0 != $userId) {
            $params['userId'] = $userId;
        }

        if ('all' != $code) {
            $params['code'] = $code;
        }

        // At most this many records per run, the ones checked longest ago first,
        // so one run stays bounded and every record still gets its turn.
        $transactions = $model->findBy($params, ['updatedAt', 'ASC'], self::RECORDS_PER_RUN)->all();

        // no pending transactions
        if (empty($transactions)) {
            return;
        }

        Helpers::debug('Verifying pending transactions...', 'INFO', [
            'params' => $params,
            'count' => count($transactions),
            'model' => $model->tableName ?? 'unknown'
        ]);

        /** @var TransactionType $transaction */
        foreach ($transactions as $transaction) {
            $paymentData = new PaymentDataType($model->getAddon());

            try {
                if ((strtotime(current_time('mysql')) - $transaction->getCreatedAt()->getTimestamp()) < 30) {
                    continue;
                }

                $paymentData->setHash($transaction->getHash());
                $paymentData->setOrder($transaction->getOrder());
                $paymentData->setParams($transaction->getParams());
                $paymentData->setUserId($transaction->getUserId());
                $paymentData->setNetwork($transaction->getNetwork());

                // set process and status
                $paymentData->setProcess(Process::PAYMENT_FINISHED);

                // A record that cannot be verified fails like one the chain
                // rejected, so the integration hears about it and can release
                // the order instead of leaving it waiting forever.
                try {
                    $paymentData->setStatus(self::verifyTransaction($transaction, $model));
                } catch (\Throwable $e) {
                    $paymentData->setStatus(false);
                    $paymentData->getParams()->set('failedReason', $e->getMessage());
                    Helpers::debug('Verifier verification error', 'ERROR', $e);
                }

                // if status is null (because transaction not validated yet), continue
                if (is_null($paymentData->getStatus())) {
                    $model->update(['updatedAt' => current_time('mysql')], ['id' => $transaction->getId()]);
                    continue;
                }

                Helpers::debug('Verifier payment finished filters before', 'INFO', $paymentData->forDebug());

                // data customizer
                $paymentData = Hook::callFilter('edit_payment_data', $paymentData);
                /** @var PaymentDataType */
                $paymentData = Hook::callFilter('before_payment_finished_' . $model->getAddon(), $paymentData);

                Helpers::debug('Verifier payment finished filters after', 'INFO', $paymentData->forDebug());

                // update transaction
                $paymentData->getModel()->updateWithPaymentData($paymentData, $transaction);

                Hook::callAction('payment_finished', $paymentData);
                Hook::callAction('payment_finished_' . $model->getAddon(), $paymentData);
            } catch (\Throwable $e) {
                // \Throwable, not \Exception: an Error from one record must not stop
                // the loop and leave every later record unverified.
                $paymentData->setStatus(false);
                Helpers::debug('Verifier payment finished error', 'ERROR', $e);
                $paymentData->getParams()->set('failedReason', $e->getMessage());
                $paymentData->getModel()->updateWithPaymentData($paymentData, $transaction);
            }
        }
    }
}
