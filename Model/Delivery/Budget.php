<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForSkuInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class Budget
{
    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param StoreManagerInterface $stores
     * @param StockResolverInterface $stocks
     * @param GetProductSalableQtyInterface $salable
     * @param GetStockItemConfigurationInterface $settings
     * @param Capacity $capacity
     * @param IsSourceItemManagementAllowedForSkuInterface $types
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stocks,
        private readonly GetProductSalableQtyInterface $salable,
        private readonly GetStockItemConfigurationInterface $settings,
        private readonly Capacity $capacity,
        private readonly IsSourceItemManagementAllowedForSkuInterface $types,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Build shared component, website and recipient limits. Never modify MSI reservations.
     *
     * @param int $storeId
     * @param Offer $offer
     * @param string $email
     */
    public function limits(int $storeId, Offer $offer, #[\SensitiveParameter] string $email): array
    {
        $store = $this->stores->getStore($storeId);
        $websiteId = (int)$store->getWebsiteId();
        $policy = $this->config->delivery($websiteId);
        $website = $this->stores->getWebsite($websiteId);
        $stockId = (int)$this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $website->getCode())->getStockId();
        $now = time();
        $mailbox = $this->encryptor->hash(strtolower($email));
        $limits = [
            "day|$websiteId|$mailbox" => [1, $policy['daily'], (intdiv($now, 86400) + 1) * 86400, 'recipient_limit'],
            "wave|$websiteId" => [1, $policy['wave'], (intdiv($now, 300) + 1) * 300, 'stock_budget'],
        ];
        $limits += $this->components($stockId, $offer->quantities, $policy);
        ksort($limits, SORT_STRING);
        return $limits;
    }

    /**
     * A backorderable selection can still be watched until its physical units arrive.
     *
     * @param string $website
     * @param int $stockId
     * @param array $quantities
     */
    public function inStock(string $website, int $stockId, array $quantities): bool
    {
        $policy = $this->config->delivery((int)$this->stores->getWebsite($website)->getId());
        if (!$policy['physical'] && !$policy['buffer']) {
            return true;
        }
        foreach ($this->components($stockId, $quantities, $policy) as [$quantity, $available]) {
            if ($available < $quantity) {
                return false;
            }
        }
        return true;
    }

    /**
     * Calculate component limits independently of invitations already issued.
     *
     * @param int $stockId
     * @param array $quantities
     * @param array $policy
     */
    private function components(int $stockId, array $quantities, array $policy): array
    {
        $now = time();
        $limits = [];
        foreach ($quantities as $sku => $qty) {
            $sku = (string)$sku;
            if (!$this->types->execute($sku)) {
                continue;
            }
            $settings = $this->settings->execute($sku, $stockId);
            if (!$settings->isManageStock()) {
                continue;
            }
            $limit = $this->capacity->available(
                $this->salable->execute($sku, $stockId),
                $settings->getMinQty(),
                (float)$qty,
                $policy,
                (bool)$settings->getBackorders()
            );
            if ($limit !== PHP_FLOAT_MAX) {
                $limits["sku|$stockId|$sku"] = [$qty, $limit, $now + $policy['hold'] * 60, 'stock_budget'];
            }
        }
        return $limits;
    }

    /**
     * Lock buckets in deterministic order inside the same transaction as the alert claim.
     *
     * The caller must roll back the whole transaction on a denied component.
     *
     * @param array $limits
     */
    public function consume(array $limits): ?string
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_product_alert_budget');
        $now = gmdate('Y-m-d H:i:s');
        foreach ($limits as $name => [$quantity, $limit, $expires, $reason]) {
            $key = hash('sha256', $name);
            $expiry = gmdate('Y-m-d H:i:s', $expires);
            $db->insertOnDuplicate($table, ['bucket' => $key, 'used' => 0, 'expires_at' => $expiry], ['bucket']);
            $row = $db->fetchRow($db->select()->from($table)->where('bucket = ?', $key)->forUpdate(true));
            $reset = $row['expires_at'] <= $now;
            $used = $reset ? 0.0 : (float)$row['used'];
            if ($used + $quantity > $limit + 0.0000001) {
                return $reason;
            }
            $db->update($table, [
                'used' => $used + $quantity, 'expires_at' => $reset ? $expiry : $row['expires_at'],
            ], ['bucket = ?' => $key]);
        }
        return null;
    }
}
