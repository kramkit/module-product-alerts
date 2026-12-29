<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Integration;

use KramKit\ProductAlerts\Model\Catalog\Catalog;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/** Seed equivalent confirmed requests only on a disposable shop with a synthetic mail transport. */
final class QueueFixture
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function seed(int $productId, array $selection, int $count): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_product_alert');
        $index = $this->resource->getTableName('kramkit_product_alert_sku');
        $storeId = (int)$this->stores->getStore()->getId();
        if ($storeId <= 0 || $count < 1 || $count > 100000
            || $db->fetchOne($db->select()->from($table, 'alert_id')->limit(1))
        ) {
            throw new RuntimeException('Use an empty disposable store and between 1 and 100000 requests.');
        }
        $offer = $this->catalog->resolve($productId, $selection, 0);
        if ($offer->salable || !$offer->quantities || isset($offer->selection['options'])) {
            throw new RuntimeException('Use a sold-out selection with known SKUs and no personalized options.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $template = [
            'store_id' => $storeId, 'group_id' => 0, 'product_id' => $productId,
            'selection' => json_encode($offer->selection, JSON_THROW_ON_ERROR), 'selection_key' => $offer->key,
            'kind' => 'stock', 'baseline' => 0, 'currency' => $offer->currency,
            'status' => 'active', 'revision' => 1, 'created_at' => $now, 'confirmed_at' => $now,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'check_at' => $now,
        ];
        for ($start = 1; $start <= $count; $start += 500) {
            $rows = $skus = [];
            $end = min($count, $start + 499);
            for ($i = $start; $i <= $end; ++$i) {
                $rows[] = $template + [
                    'recipient' => $this->encryptor->encrypt("queue$i@example.test"),
                    'request_key' => hash('sha256', 'queue-fixture-' . $i),
                ];
            }
            $db->beginTransaction();
            try {
                $db->insertMultiple($table, $rows);
                $ids = $db->fetchCol($db->select()->from($table, 'alert_id')
                    ->where('request_key IN (?)', array_column($rows, 'request_key')));
                foreach ($ids as $id) {
                    foreach ($offer->quantities as $sku => $quantity) {
                        $skus[] = ['alert_id' => $id, 'sku' => (string)$sku, 'qty' => $quantity];
                    }
                }
                foreach (array_chunk($skus, 500) as $chunk) {
                    $db->insertMultiple($index, $chunk);
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
    }
}
