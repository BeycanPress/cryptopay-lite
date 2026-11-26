<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\Services;

// Classes
use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\Models\AbstractTransaction;
// Types
use MultipleChain\Enums\AssetDirection;
use MultipleChain\Enums\TransactionStatus;
use MultipleChain\Interfaces\Models\TokenTransactionInterface;
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;
use BeycanPress\CryptoPayLite\Types\Enums\PaymentDataProcess as Process;

class Verifier
{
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
        } catch (\Exception $e) {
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
     * @return bool|null
     */
    public static function verifyTransaction(TransactionType $transaction): ?bool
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
        if ($currency->getAddress()) {
            $transaction = $provider->tokenTransaction($transactionHash);
        } else {
            $transaction = $provider->coinTransaction($transactionHash);
        }

        if (TransactionStatus::PENDING == $transaction->getStatus()) {
            return null;
        }

        // The EVM token transfer check does not look at which token moved, so
        // a transfer of any token with the same amount would pass without this.
        if (
            $transaction instanceof TokenTransactionInterface &&
            strtolower($transaction->getAddress()) !== strtolower((string) $currency->getAddress())
        ) {
            return false;
        }

        $verificationStatus = $transaction->verifyTransfer(
            AssetDirection::INCOMING,
            $receiver,
            $amount
        );

        if (TransactionStatus::CONFIRMED !== $verificationStatus) {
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

        $transactions = $model->findBy($params)->all();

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
                $paymentData->setStatus(self::verifyTransaction($transaction));

                // if status is null (because transaction not validated yet), continue
                if (is_null($paymentData->getStatus())) {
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
            } catch (\Exception $e) {
                $paymentData->setStatus(false);
                Helpers::debug('Verifier payment finished error', 'ERROR', $e);
                $paymentData->getParams()->set('failedReason', $e->getMessage());
                $paymentData->getModel()->updateWithPaymentData($paymentData, $transaction);
            }
        }
    }
}
