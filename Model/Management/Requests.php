<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

class Requests
{
    private const TABLE = 'kramkit_product_alert';
    private const VISIBLE = ['pending', 'active', 'paused', 'sending'];

    /**
     * Use the default resource connection for alert management.
     *
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Find a current request by its scoped account or guest identity.
     *
     * @param Scope $scope
     * @return array|null
     */
    public function find(Scope $scope): ?array
    {
        $select = $this->visible($scope->storeId);
        if ($scope->customerId === null) {
            $select->where('customer_id IS NULL')->where('cancel_hash = ?', $scope->cancelHash);
        } else {
            $select->where('customer_id = ?', $scope->customerId)
                ->where('alert_id = CAST(? AS UNSIGNED)', $scope->alertId);
        }

        return $this->db()->fetchRow($select) ?: null;
    }

    /**
     * Read a page for an authenticated customer in the selected store view.
     *
     * @param int $storeId
     * @param int $customerId
     * @param int $page
     * @param int $size
     * @return array{rows: array, total_count: int}
     */
    public function page(int $storeId, int $customerId, int $page, int $size): array
    {
        $count = $this->visible($storeId, ['COUNT(*)'])->where('customer_id = ?', $customerId);
        $rows = $this->visible($storeId, ['*'])->where('customer_id = ?', $customerId);
        $rows->order('alert_id DESC')->limitPage($page, $size);

        return [
            'rows' => $this->db()->fetchAll($rows),
            'total_count' => (int)$this->db()->fetchOne($count),
        ];
    }

    /**
     * A write succeeds only while the authorized row still matches the read snapshot.
     *
     * @param Scope $scope
     * @param array $snapshot
     * @param array $fields
     * @return bool
     */
    public function update(Scope $scope, array $snapshot, array $fields): bool
    {
        $fields['revision'] = (int)$snapshot['revision'] + 1;

        return (bool)$this->db()->update($this->table(), $fields, $this->where($scope, $snapshot));
    }

    /**
     * Remove the request if its authorization and version still match.
     *
     * @param Scope $scope
     * @param array $snapshot
     * @return bool
     */
    public function remove(Scope $scope, array $snapshot): bool
    {
        return (bool)$this->db()->delete($this->table(), $this->where($scope, $snapshot));
    }

    /**
     * Release the same request identity if it has expired.
     *
     * @param string $requestKey
     * @return void
     */
    public function purgeExpiredIdentity(string $requestKey): void
    {
        $this->db()->delete($this->table(), [
            'request_key = ?' => $requestKey,
            'expires_at <= ?' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Build the query for current requests with a retained destination.
     *
     * @param int $storeId
     * @param array $columns
     * @return Select
     */
    private function visible(int $storeId, array $columns = ['*']): Select
    {
        return $this->db()->select()->from($this->table(), $columns)
            ->where('store_id = ?', $storeId)
            ->where('status IN (?)', self::VISIBLE)
            ->where('recipient IS NOT NULL')
            ->where('expires_at > ?', gmdate('Y-m-d H:i:s'));
    }

    /**
     * Require matching authorization, state and revision for each write.
     *
     * @param Scope $scope
     * @param array $snapshot
     * @return array
     */
    private function where(Scope $scope, array $snapshot): array
    {
        $where = [
            'alert_id = CAST(? AS UNSIGNED)' => $snapshot['alert_id'],
            'store_id = ?' => $scope->storeId,
            'status = ?' => $snapshot['status'],
            'revision = ?' => $snapshot['revision'],
            'expires_at > ?' => gmdate('Y-m-d H:i:s'),
        ];
        if ($scope->customerId === null) {
            return $where + ['customer_id IS NULL', 'cancel_hash = ?' => $scope->cancelHash];
        }
        return $where + ['customer_id = ?' => $scope->customerId];
    }

    /**
     * Get the connection used by the alert tables.
     *
     * @return AdapterInterface
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Resolve the alert table with the installation prefix.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
