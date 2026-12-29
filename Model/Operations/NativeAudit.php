<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Operations;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

class NativeAudit
{
    public const CHANNELS = ['stock', 'price'];

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param NativePolicy $policy
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly NativePolicy $policy
    ) {
    }

    /**
     * Count native records by website and channel without exposing subscribers or record IDs.
     *
     * @param int|null $websiteId Null reports all storefront websites.
     * @param string|null $channel Null reports both stock and price subscriptions.
     */
    public function report(?int $websiteId = null, ?string $channel = null): array
    {
        if ($channel !== null && !in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Choose the stock or price channel.');
        }
        if ($websiteId !== null && $websiteId < 1) {
            throw new InvalidArgumentException('Choose a storefront website ID.');
        }
        $websites = $websiteId === null ? $this->stores->getWebsites() : [$this->stores->getWebsite($websiteId)];
        $rows = [];
        foreach ($channel === null ? self::CHANNELS : [$channel] as $type) {
            $counts = $this->nativeCounts($type, $websiteId);
            foreach ($websites as $website) {
                $id = (int)$website->getId();
                $row = [
                    'website_id' => $id, 'website_code' => $website->getCode(), 'channel' => $type,
                    'native_queue' => 0, 'native_history' => 0, 'unmapped_store' => 0,
                    'default_store_id' => (int)$website->getDefaultStore()?->getId(),
                    'native_enabled_stores' => $this->policy->enabledStores($website, $type),
                    'kramkit_enabled_stores' => $this->kramkitStores($website, $type),
                ];
                $websiteStoreIds = array_map('intval', $website->getStoreIds());
                foreach ($counts[$id] ?? [] as $count) {
                    $row['native_history'] += (int)$count['records'] - (int)$count['eligible'];
                    $row['native_queue'] += (int)$count['eligible'];
                    if (!in_array((int)$count['store_id'], $websiteStoreIds, true)) {
                        $row['unmapped_store'] += (int)$count['eligible'];
                    }
                }
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Count native subscriptions grouped by website and store.
     *
     * @param string $type
     * @param int|null $websiteId
     */
    private function nativeCounts(string $type, ?int $websiteId): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('product_alert_' . $type);
        if (!$db->isTableExists($table)) {
            return [];
        }
        $select = $db->select()->from($table, [
            'website_id', 'store_id', 'records' => 'COUNT(*)',
            'eligible' => $type === 'stock' ? 'SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END)' : 'COUNT(*)',
        ])->group(['website_id', 'store_id']);
        if ($websiteId !== null) {
            $select->where('website_id = ?', $websiteId);
        }
        $grouped = [];
        foreach ($db->fetchAll($select) as $row) {
            $grouped[$row['website_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * List store IDs where KramKit is configured for the channel.
     *
     * @param Website $website
     * @param string $type
     */
    private function kramkitStores(Website $website, string $type): array
    {
        $configured = [];
        foreach ($website->getStores() as $store) {
            $id = (int)$store->getId();
            if ($this->config->flag('enabled', $id) && $this->config->flag($type, $id)) {
                $configured[] = $id;
            }
        }
        return $configured;
    }
}
