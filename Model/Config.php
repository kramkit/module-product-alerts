<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use KramKit\ProductAlerts\Model\Operations\NativePolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    /**
     * @param ScopeConfigInterface $config
     * @param NativePolicy $native
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly NativePolicy $native
    ) {
    }

    /**
     * Check the store switch, channel and website-wide native provider settings.
     *
     * @param int $storeId
     * @param string|null $kind
     */
    public function enabled(int $storeId, ?string $kind = null): bool
    {
        if ($storeId < 1 || !$this->flag('enabled', $storeId)) {
            return false;
        }
        if ($kind === null) {
            return $this->enabled($storeId, 'stock') || $this->enabled($storeId, 'drop');
        }
        return $this->flag($kind === 'stock' ? 'stock' : 'price', $storeId)
            && !$this->native->conflicts($storeId, $kind);
    }

    /**
     * Resolve a store-scoped setting with Magento configuration inheritance.
     *
     * @param string $key
     * @param int $storeId
     */
    public function flag(string $key, int $storeId): bool
    {
        return $this->config->isSetFlag('kramkit_alerts/general/' . $key, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Bound website limits even when a value was set outside Admin.
     *
     * @param int $websiteId
     */
    public function delivery(int $websiteId): array
    {
        $limits = ['physical' => [0, 1], 'buffer' => [0, 1000000], 'ratio' => [1, 100],
            'wave' => [1, 10000], 'hold' => [5, 10080], 'daily' => [1, 100]];
        $values = [];
        foreach ($limits as $key => [$min, $max]) {
            $raw = $this->config->getValue(
                'kramkit_alerts/delivery/' . $key,
                ScopeInterface::SCOPE_WEBSITE,
                $websiteId
            );
            $values[$key] = max($min, min($max, (int)$raw));
        }
        return $values;
    }
}
