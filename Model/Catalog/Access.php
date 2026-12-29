<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;
use KramKit\CatalogPermissions\Model\Policies;
use KramKit\ProductAlerts\Api\AccessPolicyInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Throwable;

class Access
{
    private const RESTRICTED_MODULES = [
        'Magento_CatalogPermissions',
        'Magento_SharedCatalog',
        'Magento_NegotiableQuote',
        'KramKit_CustomerSpecificPricing',
    ];

    /**
     * Configure the policies that govern product alerts.
     *
     * @param Manager $modules
     * @param ScopeConfigInterface $config
     * @param ObjectManagerInterface $objects
     * @param array<string,AccessPolicyInterface> $policies Policies keyed by the covered module.
     * @param string[] $restrictedModules Additional modules that require an explicit policy.
     */
    public function __construct(
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly ObjectManagerInterface $objects,
        private readonly array $policies = [],
        private readonly array $restrictedModules = []
    ) {
    }

    /**
     * Deny unsupported authorization contexts before reading product selections or prices.
     *
     * A false result permits the alert with its price suppressed.
     *
     * @param Product $product
     * @param int $groupId
     * @param int|null $customerId
     * @return bool
     * @throws InvalidArgumentException
     */
    public function priceAllowed(Product $product, int $groupId, ?int $customerId): bool
    {
        $storeId = (int)$product->getStoreId();
        foreach (array_merge(self::RESTRICTED_MODULES, $this->restrictedModules) as $module) {
            if ($this->modules->isEnabled($module)
                && !isset($this->policies[$module])
                && !($module === 'KramKit_CustomerSpecificPricing' && !$this->config->isSetFlag(
                    'kramkit_customer_pricing/general/enabled',
                    ScopeInterface::SCOPE_STORE,
                    $storeId
                ))
            ) {
                throw new InvalidArgumentException('Product alert access could not be verified.');
            }
        }

        $this->checkCatalogPermissions($product, $storeId, $groupId, $customerId);
        $visible = true;
        foreach ($this->policies as $policy) {
            try {
                $decision = $policy->evaluate($product, $storeId, $groupId, $customerId);
            } catch (Throwable $error) {
                throw new InvalidArgumentException('Product alert access could not be verified.', 0, $error);
            }
            if (!$decision->canView || !$decision->canPurchase) {
                throw new InvalidArgumentException('Product unavailable in this store.');
            }
            $visible = $visible && $decision->canSeePrice;
        }
        return $visible;
    }

    /**
     * Evaluate the optional KramKit Catalog Permissions rules for the intended shopper.
     *
     * @param Product $product
     * @param int $storeId
     * @param int $groupId
     * @param int|null $customerId
     * @return void
     * @throws InvalidArgumentException
     */
    private function checkCatalogPermissions(Product $product, int $storeId, int $groupId, ?int $customerId): void
    {
        if (!$this->modules->isEnabled('KramKit_CatalogPermissions')
            || isset($this->policies['KramKit_CatalogPermissions'])
            || !$this->config->isSetFlag(
                'catalog/kramkit_catalogpermissions/enabled',
                ScopeInterface::SCOPE_STORE,
                $storeId
            )
        ) {
            return;
        }
        // The optional module can be absent. Its routine storefront API uses the ambient shopper session.
        try {
            $policies = $this->objects->get(Policies::class);
            $action = $policies->get($storeId, $groupId, $customerId ?? 0)->action((int)$product->getId());
        } catch (Throwable $error) {
            throw new InvalidArgumentException('Product alert access could not be verified.', 0, $error);
        }
        if ($action !== 'allow') {
            throw new InvalidArgumentException('Product unavailable in this store.');
        }
    }
}
