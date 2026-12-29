<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Api;

use KramKit\ProductAlerts\Model\Catalog\Offer;
use Magento\Catalog\Model\Product;

/** Adapters for product types with purchase configuration other than Magento's standard types. */
interface ProductTypeAdapterInterface
{
    /**
     * Describe valid choices, including unavailable choices, for this authorized shopper.
     *
     * @param Product $product
     * @param int $groupId
     * @param int|null $customerId
     * @return array
     */
    public function groups(Product $product, int $groupId, ?int $customerId): array;

    /**
     * Validate choices and live access to all components.
     *
     * Include a reusable selection, website base currency, catalog price, salability and SKU quantities.
     *
     * @param Product $product
     * @param array $selection
     * @param int $groupId
     * @param int|null $customerId
     * @return Offer
     */
    public function resolve(Product $product, array $selection, int $groupId, ?int $customerId): Offer;
}
