<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\ViewModel;

use KramKit\ProductAlerts\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class ListingLink implements ArgumentInterface
{
    /**
     * @param Config $config
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Offer direct entry only for unambiguous products in enabled stores.
     *
     * @param Product|null $product
     */
    public function url(?Product $product): ?string
    {
        $store = $this->stores->getStore();
        if (!$product || !in_array($product->getTypeId(), ['simple', 'virtual'], true)
            || $product->getHasOptions() || $product->getRequiredOptions()
            || !$this->config->enabled((int)$store->getId())
        ) {
            return null;
        }
        return $store->getUrl('productalerts/alert/index', ['id' => (int)$product->getId(), '_nosid' => true]);
    }
}
