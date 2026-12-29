<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Operations;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as Modules;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

class NativePolicy
{
    /**
     * @param ScopeConfigInterface $config
     * @param StoreManagerInterface $stores
     * @param Modules $modules
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly Modules $modules
    ) {
    }

    /**
     * Check whether native alerts are enabled for the same website and channel.
     *
     * @param int $storeId
     * @param string $kind
     */
    public function conflicts(int $storeId, string $kind): bool
    {
        if ($storeId <= 0) {
            return true;
        }
        try {
            $website = $this->stores->getWebsite((int)$this->stores->getStore($storeId)->getWebsiteId());
            return $this->enabledStores($website, $kind === 'stock' ? 'stock' : 'price') !== [];
        } catch (NoSuchEntityException) {
            return true;
        }
    }

    /**
     * List store views where the native alert channel is enabled.
     *
     * @param Website $website
     * @param string $channel
     */
    public function enabledStores(Website $website, string $channel): array
    {
        if (!$this->modules->isEnabled('Magento_ProductAlert')) {
            return [];
        }
        $path = 'catalog/productalert/allow_' . $channel;
        $enabled = [];
        foreach ($website->getStores() as $store) {
            $storeId = (int)$store->getId();
            if ($storeId > 0 && $this->config->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId)) {
                $enabled[] = $storeId;
            }
        }
        return $enabled;
    }
}
