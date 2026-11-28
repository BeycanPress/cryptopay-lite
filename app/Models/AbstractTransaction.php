<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\Models;

// Classes
use BeycanPress\CryptoPayLite\Helpers;
use BeycanPress\CryptoPayLite\PluginHero\Hook;
use BeycanPress\CryptoPayLite\PluginHero\Model\AbstractModel;
// Types
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionType;
use BeycanPress\CryptoPayLite\Types\Transaction\TransactionsType;
use BeycanPress\CryptoPayLite\Types\Enums\TransactionStatus as Status;

/**
 * General transaction table model
 */
abstract class AbstractTransaction extends AbstractModel
{
    /**
     * @var string
     * Because abstract class don't have property type, that's from php side giving error
     */
    public string $version = '1.3.1';

    /**
     * @var string
     */
    public string $addon;

    /**
     * @param string $tableName
     */
    public function __construct(string $tableName)
    {
        $this->tableName = 'cpl_' . $tableName;

        parent::__construct([
            // not unique: see allowSharedHashes()
            'hash' => [
                'type' => 'string',
                'length' => 250,
            ],
            'order' => [
                'type' => 'json'
            ],
            'orderId' => [
                'type' => 'integer',
                'nullable' => true,
            ],
            'userId' => [
                'type' => 'integer'
            ],
            'network' => [
                'type' => 'json'
            ],
            'params' => [
                'type' => 'json',
            ],
            'code' => [
                'type' => 'string',
                'length' => 50,
            ],
            'testnet' => [
                'type' => 'boolean',
            ],
            'reminderEmail' => [
                'type' => 'string',
                'length' => 250,
                'nullable' => true,
            ],
            'addresses' => [
                'type' => 'json',
            ],
            'status' => [
                'type' => 'string',
                'length' => 20,
            ],
            'updatedAt' => [
                'type' => 'timestamp'
            ],
            'createdAt' => [
                'type' => 'timestamp',
                'default' => 'current_timestamp',
            ],
        ]);

        $this->createTable();
        $this->allowSharedHashes();
    }

    /**
     * Several records may carry one hash: whoever sees a transaction can post
     * it for his own order before the buyer does, and the buyer's record must
     * still be made. Which record the transaction pays is decided when it is
     * verified (Helpers::claimTransactionHash). Tables made before had a
     * unique index on the hash; it becomes a plain one, once.
     * @return void
     */
    private function allowSharedHashes(): void
    {
        if (get_option($this->tableName . '_shared_hash')) {
            return;
        }

        $index = $this->getRow($this->prepare("SHOW INDEX FROM `{$this->tableName}` WHERE Key_name = %s", 'hash'));

        if (!$index) {
            $this->query("ALTER TABLE `{$this->tableName}` ADD INDEX `hash` (`hash`)");
        } elseif ('0' === (string) $index->Non_unique) {
            $this->query("ALTER TABLE `{$this->tableName}` DROP INDEX `hash`, ADD INDEX `hash` (`hash`)");
        }

        if (empty($this->db->last_error)) {
            update_option($this->tableName . '_shared_hash', 1);
        }
    }

    /**
     * A table made again gets its hash index again.
     * @return void
     */
    public function drop(): void
    {
        parent::drop();
        delete_option($this->tableName . '_shared_hash');
    }

    /**
     * @see AbstractModel
     * @param array<mixed> $predicates
     * @param array<string> $orderBy
     * @param int $limit
     * @param int $offset
     * @return TransactionsType
     */
    public function findBy(
        array $predicates = [],
        array $orderBy = [],
        int $limit = 0,
        int $offset = 0
    ): TransactionsType {
        $transactions = new TransactionsType();
        $rawTransactions = parent::findBy($predicates, $orderBy, $limit, $offset);
        foreach ($rawTransactions as $transaction) {
            $transactions->addTransaction(TransactionType::fromObject($transaction));
        }

        return $transactions;
    }

    /**
     * @see AbstractModel
     * @param array<mixed> $predicates
     * @param array<string> $orderBy
     * @return TransactionType|null
     */
    public function findOneBy(array $predicates = [], array $orderBy = []): ?TransactionType
    {
        if ($transaction = parent::findOneBy($predicates, $orderBy)) {
            return TransactionType::fromObject($transaction);
        }

        return null;
    }

    /**
     * @see AbstractModel
     * @param array<string> $orderBy
     * @return TransactionsType
     */
    public function findAll(array $orderBy = []): TransactionsType
    {
        return $this->findBy([], $orderBy);
    }

    /**
     * @param PaymentDataType $data
     * @param TransactionType $tx
     * @return bool
     */
    public function updateWithPaymentData(PaymentDataType $data, TransactionType $tx): bool
    {
        $tx = Hook::callFilter('transaction_update_tx', $tx, $data);
        $data = Hook::callFilter('transaction_update_data', $data, $tx);

        $params = $tx->getParams()->merge($data->getParams());

        // A null status means the blockchain has not given a final answer yet
        // (transaction still pending, or the required block confirmation count
        // is not reached). Only true/false are decisions; null must leave the
        // current status alone so the verifier can try again later.
        $status = match ($data->getStatus()) {
            true => Status::VERIFIED,
            false => Status::FAILED,
            default => null,
        };

        try {
            // Records created before 2.4.1 store the network the browser sent,
            // RPC URL included. Only the site's own network is ever contacted.
            if ($network = Helpers::resolveNetwork($tx->getNetwork())) {
                $resolvedTx = clone $tx;
                $resolvedTx->setNetwork($network);
                $pTx = Helpers::getProvider($resolvedTx)->transaction($tx->getHash());
                $tx->getAddresses()->setSender($pTx->getSigner());
            }
        } catch (\Throwable $th) {
            Helpers::debug('Update with data error', 'ERROR', $th);
        }

        $updateData = [
            'hash' => $data->getHash(),
            'params' => $params->toJson(),
            'userId' => $data->getUserId(),
            'updatedAt' => current_time('mysql'),
            'order' => $data->getOrder()->toJson(),
            'orderId' => $data->getOrder()->getId(),
            'code' => $data->getNetwork()->getCode(),
            'network' => $data->getNetwork()->toJson(),
            'addresses' => $tx->getAddresses()->toJson(),
        ];

        if (!is_null($status)) {
            $updateData['status'] = $status->getValue();
        }

        // by id: other records may carry the same hash
        $updated = (bool) $this->update($updateData, [
            'id' => $tx->getId()
        ]);

        // decided: the amount it was quoted is held for the cool-down only
        if (!is_null($status)) {
            Helpers::coolDownQuotedAmount($tx, $this->tableName . ':' . $tx->getId());
        }

        return $updated;
    }

    /**
     * @param string $hash
     * @param Status $status
     * @return bool
     */
    public function updateStatusByHash(string $hash, Status $status): bool
    {
        return (bool) $this->update([
            'status' => $status->getValue(),
            'updatedAt' => current_time('mysql')
        ], [
            'hash' => $hash
        ]);
    }

    /**
     * @param string $hash
     * @return bool
     */
    public function updateStatusToVerifiedByHash(string $hash): bool
    {
        return $this->updateStatusByHash($hash, Status::VERIFIED);
    }

    /**
     * @param string $hash
     * @return bool
     */
    public function updateStatusToFailedByHash(string $hash): bool
    {
        return $this->updateStatusByHash($hash, Status::FAILED);
    }

    /**
     * @param string $hash
     * @return bool
     */
    public function updateStatusToProcessingByHash(string $hash): bool
    {
        return $this->updateStatusByHash($hash, Status::PROCESSING);
    }

    /**
     * @param string $text
     * @param array<mixed> $params
     * @return array<array<object>,integer>
     */
    public function search(string $text, array $params = []): array
    {
        // every value goes through prepare(), and only plain column names are used
        $like = '%' . $this->db->esc_like($text) . '%';
        $where = '(hash LIKE %s OR orderId LIKE %s OR userId LIKE %s OR network LIKE %s OR addresses LIKE %s)';
        $values = array_fill(0, 5, $like);

        foreach ($params as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Za-z_]+$/', $key)) {
                continue;
            }

            $where .= " AND {$key} = %s";
            $values[] = (string) $value;
        }

        $rawTransactions = $this->getResults($this->prepare(
            "SELECT * FROM {$this->tableName} WHERE {$where} ORDER BY id DESC",
            ...$values
        ));

        $transactions = new TransactionsType();
        foreach ($rawTransactions as $transaction) {
            $transactions->addTransaction(TransactionType::fromObject($transaction));
        }

        return [
            'transactions' => $transactions,
            'count' => (int) $this->getVar($this->prepare(
                "SELECT COUNT(id) FROM {$this->tableName} WHERE {$where}",
                ...$values
            ))
        ];
    }

    /**
     * @param string $hash
     * @return TransactionType|null
     */
    public function getTransactionByHash(string $hash): ?TransactionType
    {
        return $this->findOneBy([
            'hash' => $hash
        ]);
    }

    /**
     * Several records may carry one hash, one per order: the record of the
     * given order, or the newest one when there is none.
     * @param string $hash
     * @param int|null $orderId
     * @return TransactionType|null
     */
    public function getTransactionByHashAndOrderId(string $hash, ?int $orderId): ?TransactionType
    {
        $transaction = $orderId ? $this->findOneBy(['hash' => $hash, 'orderId' => $orderId], ['id', 'DESC']) : null;
        return $transaction ?? $this->findOneBy(['hash' => $hash], ['id', 'DESC']);
    }

    /**
     * @param int $orderId
     * @return TransactionType|null
     */
    public function getTransactionByOrderId(int $orderId): ?TransactionType
    {
        return $this->findOneBy([
            'orderId' => $orderId
        ], ['id', 'DESC']);
    }

    /**
     * @param array<mixed> $params
     * @return TransactionsType
     */
    public function getRemindedPendingTransactions(array $params): TransactionsType
    {
        return $this->findBy(array_merge($params, [
            'status' => Status::PENDING->getValue(),
            ['reminderEmail', 'IS NOT', 'NULL']
        ]));
    }

    /**
     * @return array<mixed>
     */
    public function getCodes(): array
    {
        return $this->getCol("SELECT DISTINCT(code) FROM {$this->tableName} WHERE code != ''");
    }

    /**
     * @return string
     */
    public function getAddon(): string
    {
        return $this->addon;
    }
}
