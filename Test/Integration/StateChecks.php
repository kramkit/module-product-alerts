<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Integration;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Demand;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use RuntimeException;

/** Run only against an empty, isolated alert database with cron stopped. */
class StateChecks
{
    public function __construct(
        private readonly Alerts $alerts,
        private readonly Demand $report,
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function verify(int $storeId, int $productId): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_product_alert');
        $select = $db->select()->from($table);
        if ($storeId < 1 || $productId < 1 || $db->fetchRow($select)) {
            throw new RuntimeException('Use an empty test installation and a valid store and product.');
        }
        $confirm = bin2hex(random_bytes(32));
        $cancel = bin2hex(random_bytes(32));
        $bucket = bin2hex(random_bytes(16));
        $row = [
            'store_id' => $storeId, 'group_id' => 0, 'product_id' => $productId, 'selection' => '[]',
            'selection_key' => hash('sha256', 'selection'), 'recipient' => $this->encryptor->encrypt('buyer@example.test'),
            'kind' => 'stock', 'baseline' => '0.0000', 'currency' => 'EUR', 'status' => 'pending',
            'request_key' => hash('sha256', 'request'), 'confirm_hash' => hash('sha256', $confirm),
            'cancel_hash' => hash('sha256', $cancel), 'created_at' => gmdate('Y-m-d H:i:s'),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ];
        $db->beginTransaction();
        try {
            $this->check($this->alerts->allow($bucket, 1) && !$this->alerts->allow($bucket, 1), 'Rate limit');
            $this->check($this->alerts->insert($row) && !$this->alerts->insert($row), 'Active request uniqueness');
            $this->check(!$this->alerts->due(), 'No pending delivery');
            $this->check(!$this->alerts->manage($storeId + 1, 'confirm', $confirm), 'Store isolation');
            $this->check(!$this->alerts->manage($storeId, 'confirm', $cancel), 'Action isolation');
            $this->check($this->alerts->manage($storeId, 'confirm', $confirm), 'Confirmation');
            $this->check(!$this->alerts->manage($storeId, 'confirm', $confirm), 'Replay');
            $this->check(!$this->report->report($storeId + 1)['rows'], 'Report isolation');
            $this->check(count($this->report->report($storeId)['rows']) === 1, 'Confirmed demand');
            $id = (int)$this->alerts->due()[0]['alert_id'];
            $this->check($this->alerts->manage($storeId, 'cancel', $cancel), 'Cancellation');
            $this->check(!$this->alerts->claim($id, 1), 'Cancellation during evaluation');
            $this->alerts->insert($row);
            $this->alerts->manage($storeId, 'confirm', $confirm);
            $id = (int)$this->alerts->due()[0]['alert_id'];
            $this->check($this->alerts->claim($id, 1) && !$this->alerts->claim($id, 1), 'Single claim');
            $db->update($table, ['check_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['alert_id = ?' => $id]);
            $this->alerts->cleanup();
            $stale = $db->fetchRow($select);
            $this->check($stale['status'] === 'uncertain' && $stale['recipient'] === null, 'Stale send redaction');
            $this->check(!$this->alerts->due(), 'No automatic replay');
            $this->alerts->manage($storeId, 'cancel', $cancel);
            $row['expires_at'] = gmdate('Y-m-d H:i:s', time() - 60);
            $this->alerts->insert($row);
            $this->check(!$this->alerts->manage($storeId, 'confirm', $confirm), 'Expired link');
            $this->alerts->cleanup();
            $this->check(!$db->fetchRow($select), 'Expired request removed');
        } finally {
            $db->rollBack();
        }
    }

    private function check(bool $result, string $step): void
    {
        if (!$result) {
            throw new RuntimeException($step . ' failed.');
        }
    }
}
