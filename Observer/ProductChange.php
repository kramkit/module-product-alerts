<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Observer;

use KramKit\ProductAlerts\Model\Delivery\Changes;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class ProductChange implements ObserverInterface
{
    /**
     * @param Changes $changes
     */
    public function __construct(private readonly Changes $changes)
    {
    }

    /**
     * Recheck both old and current SKUs after a catalog change.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getProduct();
        if ($product) {
            $this->changes->signal([$product->getSku(), $product->getOrigData('sku')]);
        }
    }
}
