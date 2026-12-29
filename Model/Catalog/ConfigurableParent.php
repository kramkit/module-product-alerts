<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;

class ConfigurableParent
{
    /**
     * Provide a store-scoped collection for lightweight parent lookups.
     *
     * @param CollectionFactory $collections
     */
    public function __construct(private readonly CollectionFactory $collections)
    {
    }

    /**
     * Load the configurable parent and its customizable options.
     *
     * A collection lookup avoids repository extension attributes that check every sibling in inventory.
     *
     * @param int $productId
     * @param int $storeId
     * @return Product|null
     */
    public function load(int $productId, int $storeId): ?Product
    {
        $products = $this->collections->create()
            ->setStoreId($storeId)->setFlag('has_stock_status_filter', true)
            ->addIdFilter($productId)->addStoreFilter($storeId)
            ->addFieldToFilter('type_id', 'configurable')
            ->addAttributeToSelect('*')->addOptionsToResult();
        return $products->getItemById($productId);
    }
}
