<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Api;

use Magento\Catalog\Model\Product;

interface AccessPolicyInterface
{
    /**
     * Reproduce the live storefront authorization for this product.
     *
     * A null customer ID identifies a guest. Unavailable authorization data
     * must lead to denied access or an exception.
     *
     * @param Product $product
     * @param int $storeId
     * @param int $groupId
     * @param int|null $customerId
     * @return AccessDecision
     */
    public function evaluate(Product $product, int $storeId, int $groupId, ?int $customerId): AccessDecision;
}
