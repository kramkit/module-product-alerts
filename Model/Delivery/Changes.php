<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

class Changes
{
    /**
     * @param ResourceConnection $resource
     * @param LoggerInterface $logger
     */
    public function __construct(private readonly ResourceConnection $resource, private readonly LoggerInterface $logger)
    {
    }

    /**
     * Coalesce inventory and catalog changes without failing the originating write.
     *
     * @param array $skus
     */
    public function signal(array $skus): void
    {
        try {
            $rows = [];
            $now = gmdate('Y-m-d H:i:s');
            foreach ($skus as $sku) {
                if (is_string($sku) && $sku !== '') {
                    $rows[$sku] = ['sku' => $sku, 'changed_at' => $now];
                }
            }
            ksort($rows);
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->resource->getConnection()->insertOnDuplicate(
                    $this->resource->getTableName('kramkit_product_alert_change'),
                    $chunk,
                    ['changed_at']
                );
            }
        } catch (\Throwable $e) {
            // The periodic reconciliation remains authoritative even if indexing is temporarily unavailable.
            $this->logger->warning('Product alert inventory signal unavailable.', ['type' => $e::class]);
        }
    }

    /**
     * Advance affected active requests while preserving the transport retry delay.
     */
    public function wake(): void
    {
        $db = $this->resource->getConnection();
        $changes = $this->resource->getTableName('kramkit_product_alert_change');
        $sku = $this->resource->getTableName('kramkit_product_alert_sku');
        $alerts = $this->resource->getTableName('kramkit_product_alert');
        $db->beginTransaction();
        try {
            $batch = $db->fetchCol($db->select()->from($changes, 'sku')
                ->order(['changed_at', 'sku'])->limit(250)->forUpdate(true));
            if ($batch) {
                $ids = $db->select()->from($sku, 'alert_id')->where('sku IN (?)', $batch);
                $now = gmdate('Y-m-d H:i:s');
                $db->update($alerts, ['check_at' => $now], [
                    'alert_id IN (' . $ids . ')', 'status = ?' => 'active', 'check_at > ?' => $now,
                    'attempts = ?' => 0,
                ]);
                $db->delete($changes, ['sku IN (?)' => $batch]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
