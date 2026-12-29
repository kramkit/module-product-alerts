<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\SelectionCodec;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Store\Model\StoreManagerInterface;

class Review
{
    /**
     * @param CustomerRepositoryInterface $customers
     * @param Share $sharing
     * @param StoreManagerInterface $stores
     * @param Catalog $catalog
     * @param SelectionCodec $codec
     */
    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
        private readonly Share $sharing,
        private readonly StoreManagerInterface $stores,
        private readonly Catalog $catalog,
        private readonly SelectionCodec $codec
    ) {
    }

    /**
     * Check the address, customer group and account sharing policy at handoff.
     *
     * @param array $alert
     * @param string $email
     */
    public function eligible(array $alert, string $email): bool
    {
        if ($email === '') {
            return false;
        }
        if (!$alert['customer_id']) {
            return (int)$alert['group_id'] === 0;
        }
        $customer = $this->customers->getById((int)$alert['customer_id']);
        $store = $this->stores->getStore((int)$alert['store_id']);
        return (!$this->sharing->isWebsiteScope() || (int)$customer->getWebsiteId() === (int)$store->getWebsiteId())
            && (int)$customer->getGroupId() === (int)$alert['group_id']
            && strcasecmp($email, (string)$customer->getEmail()) === 0;
    }

    /**
     * Rebuild the stored offer under the original authenticated customer context.
     *
     * @param array $row
     */
    public function resolve(array $row): Offer
    {
        return $this->catalog->resolve(
            (int)$row['product_id'],
            $this->codec->decode($row['selection']),
            (int)$row['group_id'],
            $row['customer_id'] ? (int)$row['customer_id'] : null
        );
    }
}
