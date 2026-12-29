<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use KramKit\ProductAlerts\Model\Delivery\Budget;
use Magento\InventorySalesApi\Api\AreProductsSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\Data\IsProductSalableForRequestedQtyRequestInterfaceFactory;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;

class Availability
{
    /**
     * @param Budget $budget
     * @param StockResolverInterface $stocks
     * @param IsProductSalableForRequestedQtyRequestInterfaceFactory $requests
     * @param AreProductsSalableForRequestedQtyInterface $salability
     */
    public function __construct(
        private readonly Budget $budget,
        private readonly StockResolverInterface $stocks,
        private readonly IsProductSalableForRequestedQtyRequestInterfaceFactory $requests,
        private readonly AreProductsSalableForRequestedQtyInterface $salability
    ) {
    }

    /**
     * Verify all SKU quantities against the website stock including reservations.
     *
     * @param string $website
     * @param float[] $quantities Combined quantities keyed by SKU.
     */
    public function check(string $website, array $quantities): bool
    {
        $stockId = (int)$this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $website)->getStockId();
        $components = $quantities;
        $requests = [];
        foreach ($quantities as $sku => $qty) {
            $requests[] = $this->requests->create(['sku' => (string)$sku, 'qty' => $qty]);
        }
        foreach ($this->salability->execute($requests, $stockId) as $result) {
            $sku = $result->getSku();
            if (!isset($quantities[$sku]) || $result->getStockId() !== $stockId || !$result->isSalable()) {
                return false;
            }
            unset($quantities[$sku]);
        }
        return $requests && !$quantities && $this->budget->inStock($website, $stockId, $components);
    }
}
