<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;

class Quantity
{
    /**
     * Provide product and store inventory configuration for purchase quantity validation.
     *
     * @param StockRegistryInterface $stock
     * @param StockConfigurationInterface $configuration
     */
    public function __construct(
        private readonly StockRegistryInterface $stock,
        private readonly StockConfigurationInterface $configuration
    ) {
    }

    /**
     * Fetch purchase constraints in the explicit store and customer group.
     *
     * @param Product $product
     * @param int $groupId
     * @return array
     */
    public function rules(Product $product, int $groupId): array
    {
        $item = $this->stock->getStockItem((int)$product->getId());
        $storeId = $product->getStoreId();
        $min = $item->getUseConfigMinSaleQty()
            ? $this->configuration->getMinSaleQty($storeId, $groupId)
            : $item->getMinSaleQty();
        $max = $item->getUseConfigMaxSaleQty()
            ? $this->configuration->getMaxSaleQty($storeId, $groupId)
            : $item->getMaxSaleQty();
        $enabled = $item->getUseConfigEnableQtyInc()
            ? $this->configuration->getEnableQtyIncrements($storeId)
            : $item->getEnableQtyIncrements();
        $increment = !$enabled ? 0.0 : ($item->getUseConfigQtyIncrements()
            ? (float)$this->configuration->getQtyIncrements($storeId)
            : (float)$item->getQtyIncrements());
        $decimal = (bool)$item->getIsQtyDecimal();
        if (!$decimal) {
            $increment = (int)$increment;
        }

        return [
            'min' => (float)$min,
            'max' => (float)$max,
            'increment' => (float)$increment,
            'decimal' => $decimal,
        ];
    }

    /**
     * Validate the requested quantity or choose the smallest permitted quantity.
     *
     * @param Product $product
     * @param int $groupId
     * @param float|null $requested
     * @return float
     * @throws InvalidArgumentException
     */
    public function resolve(Product $product, int $groupId, ?float $requested): float
    {
        $rules = $this->rules($product, $groupId);
        $quantity = $requested ?? $this->minimum($rules);
        $this->validate($quantity, $rules);
        return $quantity;
    }

    /**
     * Round the minimum sale quantity up to the next allowed increment.
     *
     * @param array $rules
     * @return float
     */
    public function minimum(array $rules): float
    {
        $step = $rules['increment'] > 0 ? $rules['increment'] : ($rules['decimal'] ? 0.0001 : 1.0);
        $min = $rules['min'] > 0 ? $rules['min'] : max(1.0, $step);
        return $step * ceil($this->units($min) / $this->units($step));
    }

    /**
     * Enforce the minimum, maximum, precision and increment of an order quantity.
     *
     * @param float $quantity
     * @param array $rules
     * @return void
     * @throws InvalidArgumentException
     */
    public function validate(float $quantity, array $rules): void
    {
        $units = $this->units($quantity);
        $increment = $this->units($rules['increment']);
        if ($units <= 0 || $units < $this->units($rules['min'])
            || ($rules['max'] > 0 && $units > $this->units($rules['max']))
            || (!$rules['decimal'] && $units % 10000)
            || ($increment > 0 && $units % $increment)
        ) {
            throw new InvalidArgumentException('Quantity does not meet the purchase requirements for this product.');
        }
    }

    /**
     * Check the explicit stock switch without loading composite product families.
     *
     * @param Product $product
     * @return bool
     */
    public function enabled(Product $product): bool
    {
        return (bool)$this->stock->getStockItem((int)$product->getId())->getIsInStock();
    }

    /**
     * Represent a four-decimal quantity as integer units for exact increment checks.
     *
     * @param float $quantity
     * @return int
     */
    private function units(float $quantity): int
    {
        return (int)round($quantity * 10000);
    }
}
