<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Encryption\EncryptorInterface;

class Alerts
{
    private const TABLE = 'kramkit_product_alert';
    private const COUNTERS = 'kramkit_product_alert_limit';

    /**
     * @param ResourceConnection $resource
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Use the default resource shared with the catalog and store tables.
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Resolve the subscription table with any installation prefix.
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * Increment the current UTC hour bucket and check the request limit.
     *
     * @param string $identity
     * @param int $limit
     */
    public function allow(string $identity, int $limit): bool
    {
        $table = $this->resource->getTableName(self::COUNTERS);
        $hour = intdiv(time(), 3600);
        $key = $this->encryptor->hash('product-alert|' . $hour . '|' . $identity);
        $this->db()->insertOnDuplicate($table, [
            'bucket' => $key,
            'attempts' => 1,
            'expires_at' => gmdate('Y-m-d H:i:s', ($hour + 1) * 3600),
        ], ['attempts' => new \Zend_Db_Expr('attempts + 1')]);
        return (int)$this->db()->fetchOne(
            $this->db()->select()->from($table, 'attempts')->where('bucket = ?', $key)
        ) <= $limit;
    }

    /**
     * Register a request once, allowing a matching expired request to be replaced.
     *
     * @param array $row
     * @param array $quantities
     */
    public function insert(array $row, array $quantities = []): bool
    {
        $this->db()->delete($this->table(), [
            'request_key = ?' => $row['request_key'], 'expires_at <= ?' => gmdate('Y-m-d H:i:s'),
        ]);
        $db = $this->db();
        $db->beginTransaction();
        try {
            try {
                $db->insert($this->table(), $row);
            } catch (DuplicateException) {
                // A duplicate is an expected result, including inside an outer transaction.
                $db->commit();
                return false;
            }
            $id = (int)$db->lastInsertId($this->table());
            $this->index($id, $quantities);
            $db->commit();
            return true;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Maintain the selection’s SKU quantities for change signals and component demand.
     *
     * @param int $id
     * @param array $quantities
     */
    public function index(int $id, array $quantities): void
    {
        if (!$quantities) {
            return;
        }
        $table = $this->resource->getTableName('kramkit_product_alert_sku');
        $rows = [];
        foreach ($quantities as $sku => $quantity) {
            $rows[] = [
                'alert_id' => $id, 'sku' => (string)$sku, 'qty' => $quantity,
            ];
        }
        $this->db()->insertOnDuplicate($table, $rows, ['qty']);
    }

    /**
     * Remove an unconfirmed request when confirmation delivery fails.
     *
     * @param string $digest
     */
    public function discardPending(string $digest): void
    {
        $this->db()->delete($this->table(), ['confirm_hash = ?' => $digest, 'status = ?' => 'pending']);
    }

    /**
     * Consume a store-bound confirmation or cancellation token in one database statement.
     *
     * @param int $storeId
     * @param string $action
     * @param string $token
     */
    public function manage(int $storeId, string $action, string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }
        $digest = hash('sha256', $token);
        $where = ['store_id = ?' => $storeId, 'expires_at > ?' => gmdate('Y-m-d H:i:s')];
        if ($action === 'cancel') {
            return (bool)$this->db()->delete($this->table(), $where + [
                'cancel_hash = ?' => $digest, 'status != ?' => 'sending',
            ]);
        }
        return $action === 'confirm' && (bool)$this->db()->update($this->table(), [
            'status' => 'active', 'confirm_hash' => null, 'revision' => new \Zend_Db_Expr('revision + 1'),
            'attempts' => 0, 'reason' => null, 'last_checked_at' => null, 'first_due_at' => null,
            'confirmed_at' => gmdate('Y-m-d H:i:s'), 'check_at' => gmdate('Y-m-d H:i:s'),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 90 * 86400),
        ], $where + ['confirm_hash = ?' => $digest, 'status = ?' => 'pending']);
    }

    /**
     * Read a bounded set of confirmed requests in scheduling order.
     */
    public function due(): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $sku = $this->resource->getTableName('kramkit_product_alert_sku');
        $indexed = $this->db()->select()->from(['s' => $sku], ['alert_id'])->where('s.alert_id = a.alert_id');
        return $this->db()->fetchAll(
            $this->db()->select()->from(['a' => $this->table()])
                ->columns(['indexed' => new \Zend_Db_Expr('EXISTS (' . $indexed . ')')])
                ->where('status = ?', 'active')
                ->where('check_at <= ?', $now)->where('expires_at > ?', $now)
                ->order(['check_at ASC', 'confirmed_at ASC', 'alert_id ASC'])->limit(500)
        );
    }

    /**
     * Record the reason for waiting without reviving a cancelled or claimed request.
     *
     * @param int $id
     * @param string $reason
     * @param int $revision
     */
    public function postpone(int $id, string $reason, int $revision): void
    {
        $this->postponeMany([$id], $reason, $revision);
    }

    /**
     * Move unchanged requests together without touching concurrent shopper edits.
     *
     * @param array $ids
     * @param string $reason
     * @param int $revision
     */
    public function postponeMany(array $ids, string $reason, int $revision): void
    {
        $this->db()->update($this->table(), [
            'first_due_at' => in_array($reason, ['recipient_limit', 'stock_budget'], true)
                ? new \Zend_Db_Expr('COALESCE(first_due_at, UTC_TIMESTAMP())') : null,
            'reason' => $reason, 'last_checked_at' => gmdate('Y-m-d H:i:s'),
            'check_at' => gmdate('Y-m-d H:i:s', time() + 300),
        ], ['alert_id IN (?)' => $ids, 'status = ?' => 'active', 'revision = ?' => $revision]);
    }

    /**
     * Win the right to hand off this revision once while it is active and due.
     *
     * @param int $id
     * @param int $revision
     */
    public function claim(int $id, int $revision): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        return (bool)$this->db()->update($this->table(), [
            'status' => 'sending', 'check_at' => $now, 'last_checked_at' => $now,
            'attempts' => new \Zend_Db_Expr('attempts + 1'),
        ], [
            'alert_id = ?' => $id, 'status = ?' => 'active', 'revision = ?' => $revision,
            'check_at <= ?' => $now, 'expires_at > ?' => $now,
        ]);
    }

    /**
     * Commit the transport result and remove the encrypted destination atomically.
     *
     * @param int $id
     * @param string|null $receipt
     */
    public function finish(int $id, ?string $receipt): void
    {
        $status = $receipt === null ? 'uncertain' : 'sent';
        $fields = $this->terminal($status);
        $ledger = ['status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s')];
        if ($receipt !== null) {
            $fields['cancel_hash'] = hash('sha256', $receipt);
        } else {
            $ledger += [
                'reason' => 'unknown_handoff', 'recipient_key' => null, 'click_hash' => null, 'match_request' => null,
            ];
        }
        $where = ['alert_id = ?' => $id, 'status = ?' => 'sending'];
        $db = $this->db();
        $db->beginTransaction();
        try {
            $db->update($this->table(), $fields, $where);
            $db->update($this->resource->getTableName('kramkit_product_alert_delivery'), $ledger, $where);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Expire requests and limits and retire stale handoffs without resending.
     */
    public function cleanup(): void
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        $expired = ['expires_at <= ?' => $now];
        foreach ([self::COUNTERS, 'kramkit_product_alert_budget'] as $table) {
            $db->delete($this->resource->getTableName($table), $expired);
        }
        $stale = gmdate('Y-m-d H:i:s', time() - 1800);
        $db->update($this->table(), $this->terminal('uncertain'), ['status = ?' => 'sending','check_at < ?' => $stale]);
        $db->delete($this->table(), $expired + ['status != ?' => 'sending']);
        $ledger = $this->resource->getTableName('kramkit_product_alert_delivery');
        $db->update($ledger, [
            'status' => 'uncertain', 'updated_at' => $now, 'reason' => 'worker_interrupted',
            'recipient_key' => null, 'click_hash' => null, 'match_request' => null,
        ], ['status = ?' => 'sending', 'updated_at < ?' => $stale]);
        $limit = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        $db->update($ledger, ['recipient_key' => null, 'click_hash' => null, 'match_request' => null], [
            'recipient_key IS NOT NULL', 'COALESCE(clicked_at, updated_at) < ?' => $limit,
        ]);
        $db->delete($ledger, ['created_at < ?' => gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
    }

    /**
     * Return the redacted request fields retained for seven days.
     *
     * @param string $status
     */
    public function terminal(string $status): array
    {
        return [
            'status' => $status, 'reason' => null, 'recipient' => null, 'customer_id' => null,
            'selection' => '[]', 'request_key' => null, 'check_at' => null, 'remind' => 0, 'tracking' => 0,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 7 * 86400),
        ];
    }
}
