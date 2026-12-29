<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;
use KramKit\ProductAlerts\Api\ProductTypeAdapterInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Downloadable\Model\Link;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForSkuInterface;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Msrp\Model\Config as MsrpConfig;
use Magento\Msrp\Model\Msrp as MsrpModel;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Catalog
{
    public const TYPES = ['simple', 'virtual', 'downloadable', 'configurable', 'grouped', 'bundle', 'giftcard'];

    private const ASSOCIATED_TYPES = ['simple', 'virtual', 'downloadable'];

    /**
     * Provide catalog, pricing and inventory services for rebuilding offers.
     *
     * @param ProductRepositoryInterface $products
     * @param CollectionFactory $collections
     * @param StoreManagerInterface $stores
     * @param Availability $availability
     * @param Choices $choices
     * @param GiftCard $giftCard
     * @param Msrp $msrp
     * @param Quantity $quantity
     * @param PurchaseOptions $options
     * @param Access $access
     * @param ScopeConfigInterface $config
     * @param MsrpConfig $msrpConfig
     * @param MsrpModel $msrpModel
     * @param IsSourceItemManagementAllowedForSkuInterface $msiTypes
     * @param StockStateInterface $stockState
     * @param ConfigurableParent $configurables
     * @param array<string,ProductTypeAdapterInterface> $adapters Adapters keyed by product type.
     */
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly Availability $availability,
        private readonly Choices $choices,
        private readonly GiftCard $giftCard,
        private readonly Msrp $msrp,
        private readonly Quantity $quantity,
        private readonly PurchaseOptions $options,
        private readonly Access $access,
        private readonly ScopeConfigInterface $config,
        private readonly MsrpConfig $msrpConfig,
        private readonly MsrpModel $msrpModel,
        private readonly IsSourceItemManagementAllowedForSkuInterface $msiTypes,
        private readonly StockStateInterface $stockState,
        private readonly ConfigurableParent $configurables,
        private readonly array $adapters = []
    ) {
    }

    /**
     * Check whether the product type has built-in support or a registered adapter.
     *
     * @param string $type
     * @return bool
     */
    public function supports(string $type): bool
    {
        return in_array($type, self::TYPES, true) || isset($this->adapters[$type]);
    }

    /**
     * Load and authorize a product in the current store for the intended shopper.
     *
     * @param int $id
     * @param int $groupId
     * @param bool $parent Whether to require visibility on its own storefront page.
     * @param int|null $customerId
     * @return Product
     * @throws InvalidArgumentException
     */
    public function load(int $id, int $groupId, bool $parent = true, ?int $customerId = null): Product
    {
        $store = $this->stores->getStore();
        $product = $parent ? $this->configurables->load($id, (int)$store->getId()) : null;
        $product ??= $this->products->getById($id, false, (int)$store->getId(), true);
        if (!$store->isActive() || !$product instanceof Product
            || !$this->supports((string)$product->getTypeId())
            || (int)$product->getStatus() !== Status::STATUS_ENABLED
            || !in_array((int)$store->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
            || ($parent && (int)$product->getVisibility() <= Visibility::VISIBILITY_NOT_VISIBLE)
        ) {
            throw new InvalidArgumentException('Product unavailable in this store.');
        }
        $product = clone $product;
        $product->setCustomerGroupId($groupId);
        $product->setData('product_alerts_show_price', $this->access->priceAllowed($product, $groupId, $customerId));
        return $product;
    }

    /**
     * Build the alert chooser, including unavailable choices the shopper may purchase when stocked.
     *
     * @param Product $parent
     * @param int|null $customerId
     * @return array
     */
    public function groups(Product $parent, ?int $customerId = null): array
    {
        $type = $parent->getTypeInstance();
        $groupId = (int)$parent->getCustomerGroupId();
        switch ($parent->getTypeId()) {
            case 'configurable':
            case 'grouped':
                $configurable = $parent->getTypeId() === 'configurable';
                $ids = array_merge(...array_values($type->getChildrenIds($parent->getId())));
                $group = $this->associatedGroup($configurable);
                if (!$ids) {
                    return [$group];
                }
                $attributes = $configurable ? $type->getUsedProductAttributes($parent) : [];
                $fields = ['name', 'status'];
                foreach ($attributes as $attribute) {
                    $fields[] = $attribute->getAttributeCode();
                }
                $children = $this->collections->create()->setStoreId($parent->getStoreId())
                    ->setFlag('has_stock_status_filter', true)
                    ->addStoreFilter($parent->getStoreId())->addIdFilter($ids)
                    ->addAttributeToSelect($fields)->addAttributeToFilter('status', Status::STATUS_ENABLED)
                    ->addFilterByRequiredOptions();
                $labels = [];
                foreach ($attributes as $attribute) {
                    foreach ($attribute->getSource()->getAllOptions(false) as $option) {
                        if (isset($option['value'], $option['label']) && is_scalar($option['value'])) {
                            $labels[$attribute->getAttributeCode()][$option['value']] = $option['label'];
                        }
                    }
                }
                foreach ($children as $child) {
                    if (!in_array($child->getTypeId(), self::ASSOCIATED_TYPES, true)
                        || !$this->chooserAllowed($child, $groupId, $customerId)
                    ) {
                        continue;
                    }
                    $id = (int)$child->getId();
                    $group['items'][$id] = $this->associatedLabel($child, $attributes, $labels);
                    if (!$configurable) {
                        $group['quantities'][$id] = [
                            'default' => $this->quantity->minimum($this->quantity->rules($child, $groupId)),
                            'changeable' => true,
                        ];
                    }
                }
                natcasesort($group['items']);
                return [$group];
            case 'bundle':
                return $this->bundle($parent, null, $groupId, $customerId)[0];
            case 'downloadable':
                if ($parent->getLinksPurchasedSeparately()) {
                    return [$this->downloadGroup($type->getLinks($parent))];
                }
        }
        return ($this->adapters[$parent->getTypeId()] ?? null)?->groups($parent, $groupId, $customerId) ?? [];
    }

    /**
     * Return customizable purchase options for the alert form.
     *
     * @param Product $parent
     * @return array
     */
    public function purchaseOptions(Product $parent): array
    {
        return $this->options->describe($parent);
    }

    /**
     * Reconstruct the exact selection, purchasability and current catalog subtotal.
     *
     * @param int $productId
     * @param array $picks A list of IDs or the full selection payload.
     * @param int $groupId
     * @param int|null $customerId
     * @return Offer
     * @throws InvalidArgumentException
     */
    public function resolve(int $productId, array $picks, int $groupId, ?int $customerId = null): Offer
    {
        $parent = $this->load($productId, $groupId, true, $customerId);
        $type = $parent->getTypeId();
        $store = $this->stores->getStore();
        $currency = (string)$store->getBaseCurrencyCode();
        $taxIncluded = (bool)$this->config->isSetFlag(
            'tax/calculation/price_includes_tax',
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        );
        $url = $parent->getUrlModel()->getUrlInStore($parent, ['_nosid' => true]);

        if (!in_array($type, self::TYPES, true)) {
            return $this->resolveAdapter($parent, $picks, $groupId, $customerId, $currency, $taxIncluded, $url);
        }

        $request = new Selection($picks, $this->choices);
        $ids = $request->picks;
        if (($type !== 'giftcard' && $request->giftCardAmount !== null)
            || ($type === 'grouped' && $request->quantity !== null)
            || (!in_array($type, ['grouped', 'bundle'], true) && $request->quantities)
            || array_diff_key($request->quantities, array_fill_keys($ids, true))
        ) {
            throw new InvalidArgumentException('Invalid quantity or amount for this product selection.');
        }

        $identity = [$productId, $type, $parent->getSku(), $ids];
        $names = [$parent->getName()];
        $configurable = $type === 'configurable';
        $composite = in_array($type, ['bundle', 'configurable', 'grouped'], true);
        $salable = $composite ? $this->quantity->enabled($parent) : (bool)$parent->isSalable();
        $visible = $this->showsPrice($parent, $composite);
        $skuQuantities = [];
        $skuProducts = [];
        $lineQuantities = [];
        $quantity = null;
        $buyRequest = [];
        $price = 0.0;
        $checkMsi = true;
        [$customOptions, $optionLabels, $safeOptions, $optionIdentity] = $this->options->apply(
            $parent,
            $request->options
        );
        switch ($type) {
            case 'configurable':
            case 'grouped':
                if (!$ids || ($configurable && count($ids) !== 1)) {
                    throw new InvalidArgumentException('Choose an associated product.');
                }
                $instance = $parent->getTypeInstance();
                $attributes = $configurable ? $instance->getUsedProductAttributes($parent) : [];
                if ($configurable && !$attributes) {
                    throw new InvalidArgumentException('Configurable attributes are unavailable.');
                }
                foreach ($ids as $id) {
                    if (!in_array($productId, array_map('intval', $instance->getParentIdsByChild($id)), true)) {
                        throw new InvalidArgumentException('Invalid associated product.');
                    }
                    $child = $this->load($id, $groupId, false, $customerId);
                    if (!in_array($child->getTypeId(), self::ASSOCIATED_TYPES, true) || $child->getRequiredOptions()
                        || ($child->getTypeId() === 'downloadable' && $child->getLinksPurchasedSeparately())
                    ) {
                        throw new InvalidArgumentException('Invalid associated product.');
                    }
                    $identity[] = [$child->getSku(), $child->getTypeId()];
                    $requested = $configurable ? $request->quantity : $request->componentQuantity($id);
                    $units = $this->quantity->resolve($child, $groupId, $requested ?? ($request->legacy ? 1.0 : null));
                    $label = $this->associatedLabel($child, $attributes);
                    $names[] = $configurable || $units === 1.0 ? $label : $units . ' × ' . $label;
                    $visible = $visible && $this->showsPrice($child);
                    $salable = $salable && (bool)$child->isSalable();
                    $sku = $child->getSku();
                    $skuQuantities[$sku] = $units;
                    if ($configurable) {
                        $quantity = $units;
                        [$attributeIdentity, $buyRequest['super_attribute']] = $this->variantAttributes(
                            $child,
                            $attributes
                        );
                        array_push($identity, ...$attributeIdentity);
                        $parent->addCustomOption('simple_product', (string)$id, $child);
                        if ($visible) {
                            $price = $parent->getFinalPrice($units) * $units;
                        }
                    } else {
                        $lineQuantities[$id] = $units;
                        $buyRequest['super_group'][$id] = $units;
                        if ($visible) {
                            $price += $child->getFinalPrice($units) * $units;
                        }
                    }
                    if ($child->getTypeId() === 'downloadable') {
                        $links = $child->getTypeInstance()->getLinks($child);
                        if (!$links) {
                            throw new InvalidArgumentException('No downloadable files are available.');
                        }
                        $identity[] = $this->downloadIdentity($links, (int)$store->getId());
                    }
                }
                if ($type === 'grouped' && $customOptions) {
                    throw new InvalidArgumentException('Customizable options are unavailable for a grouped purchase.');
                }
                break;

            case 'bundle':
                [$groups, $parts] = $this->bundle($parent, $ids, $groupId, $customerId);
                $this->choices->validate($groups, $ids);
                $identity[] = (int)$parent->getPriceType();
                if ($customOptions) {
                    // Bundle SKU generation expects this quote option whenever custom options exist.
                    // Add selected component prices separately so out-of-stock items remain in the subtotal.
                    $parent->addCustomOption('bundle_selection_ids', '[]');
                }
                $quantity = $this->quantity->resolve(
                    $parent,
                    $groupId,
                    $request->quantity ?? ($request->legacy ? 1.0 : null)
                );
                foreach ($ids as $id) {
                    $part = $parts[$id];
                    $child = $this->load((int)$part->getId(), $groupId, false, $customerId);
                    if (!in_array($child->getTypeId(), ['simple', 'virtual'], true) || $child->getRequiredOptions()) {
                        throw new InvalidArgumentException('Invalid bundle component.');
                    }
                    $optionId = (int)$part->getOptionId();
                    $amount = $request->componentQuantity($id);
                    $default = (float)$part->getSelectionQty() ?: 1.0;
                    $changeable = (bool)$part->getSelectionCanChangeQty();
                    if ($amount !== null && !$changeable && $amount !== $default) {
                        throw new InvalidArgumentException('This bundle component has a fixed quantity.');
                    }
                    $amount ??= $default;
                    if ($amount <= 0) {
                        throw new InvalidArgumentException('Invalid bundle component quantity.');
                    }
                    $lineQuantities[$id] = $amount;
                    $sku = $child->getSku();
                    $identity[] = [$optionId, (int)$child->getId(), $sku, $amount];
                    $names[] = $amount . ' × ' . $child->getName() . ' · ' . $sku;
                    $skuQuantities[$sku] = ($skuQuantities[$sku] ?? 0.0) + $amount * $quantity;
                    $skuProducts[$sku] = $child;
                    $visible = $visible && $this->showsPrice($child);
                    $salable = $salable && (bool)$child->isSalable();
                    if ($groups[$optionId]['multiple']) {
                        $buyRequest['bundle_option'][$optionId][] = $id;
                        if ($changeable) {
                            $buyRequest['bundle_option_qty'][$optionId][$id] = $amount;
                        }
                    } else {
                        $buyRequest['bundle_option'][$optionId] = $id;
                        if ($changeable) {
                            $buyRequest['bundle_option_qty'][$optionId] = $amount;
                        }
                    }
                    foreach (['selection_price_type', 'selection_price_value', 'selection_qty'] as $field) {
                        $child->setData($field, $part->getData($field));
                    }
                    if ($visible) {
                        // Keep sold-out components in the comparison subtotal.
                        $child->unsetData('final_price');
                        $price += $parent->getPriceModel()->getSelectionFinalTotalPrice(
                            $parent,
                            $child,
                            $quantity,
                            $amount
                        );
                    }
                }
                foreach ($skuProducts as $sku => $child) {
                    $this->quantity->validate($skuQuantities[$sku], $this->quantity->rules($child, $groupId));
                }
                if ($visible) {
                    $price = ($parent->getFinalPrice($quantity) + $price) * $quantity;
                }
                break;

            case 'giftcard':
                $this->choices->validate([], $ids);
                if ($customOptions) {
                    throw new InvalidArgumentException('Customizable options are unavailable for gift card alerts.');
                }
                if (!$visible && $request->giftCardAmount !== null) {
                    throw new InvalidArgumentException('Gift card amounts are unavailable in this store.');
                }
                $identity[] = ['giftcard_type', (int)$parent->getGiftcardType()];
                [$giftAmount, $kind] = $this->giftCard->resolve(
                    (array)$parent->getGiftcardAmounts(),
                    (int)$store->getWebsiteId(),
                    (bool)$parent->getAllowOpenAmount(),
                    $parent->getOpenAmountMin(),
                    $parent->getOpenAmountMax(),
                    $request->giftCardAmount
                );
                $quantity = $this->quantity->resolve(
                    $parent,
                    $groupId,
                    $request->quantity ?? ($request->legacy ? 1.0 : null)
                );
                if ($request->giftCardAmount === null) {
                    $names[] = (string)__('Lowest available gift card amount');
                } else {
                    $names[] = (string)__('Gift card amount %1 %2', $currency, $giftAmount);
                    $identity[] = [$kind, $giftAmount];
                }
                $sku = $parent->getSku();
                $skuQuantities[$sku] = $quantity;
                $checkMsi = $this->msiTypes->execute($sku);
                if (!$checkMsi && $salable) {
                    $salable = !$this->stockState->checkQuoteItemQty(
                        $productId,
                        $quantity,
                        $quantity,
                        $quantity,
                        $store->getWebsiteId()
                    )->getHasError();
                }
                $price = $giftAmount * $quantity;
                break;

            default:
                if ($type === 'downloadable') {
                    $links = $parent->getTypeInstance()->getLinks($parent);
                    if (!$links) {
                        throw new InvalidArgumentException('No downloadable files are available.');
                    }
                    $separate = (bool)$parent->getLinksPurchasedSeparately();
                    $group = $this->downloadGroup($links);
                    $this->choices->validate($separate ? [$group] : [], $ids);
                    if ($separate) {
                        $parent->addCustomOption('downloadable_link_ids', implode(',', $ids));
                        $links = array_intersect_key($links, array_fill_keys($ids, true));
                        $buyRequest['links'] = $ids;
                        foreach ($ids as $id) {
                            $names[] = $group['items'][$id];
                        }
                    }
                    $identity[] = [$separate, $this->downloadIdentity($links, (int)$store->getId())];
                } else {
                    $this->choices->validate([], $ids);
                }
                $quantity = $this->quantity->resolve(
                    $parent,
                    $groupId,
                    $request->quantity ?? ($request->legacy ? 1.0 : null)
                );
                $skuQuantities[$identity[2]] = $quantity;
                if ($visible) {
                    $price = $parent->getFinalPrice($quantity) * $quantity;
                }
        }
        if ($checkMsi && $salable) {
            $website = $this->stores->getWebsite($store->getWebsiteId());
            $salable = $this->availability->check((string)$website->getCode(), $skuQuantities);
        }
        if ($configurable && $salable) {
            // Magento's purchase lookup can hide an unavailable variant. Resolve its exact
            // relationship for alerts and require the native match when it can be purchased.
            $configuredChild = $parent->getTypeInstance()->getProductByAttributes(
                $buyRequest['super_attribute'],
                $parent
            );
            if (!$configuredChild || (int)$configuredChild->getId() !== $ids[0]) {
                throw new InvalidArgumentException(
                    'The selected variant no longer matches the purchase configuration.'
                );
            }
        }
        if ($quantity !== null) {
            $buyRequest['qty'] = $quantity;
            if ($quantity !== 1.0) {
                $identity[] = ['qty', $quantity];
                $names[] = (string)__('Quantity %1', $quantity);
            }
        }
        if ($type === 'grouped' && (count($lineQuantities) !== 1 || reset($lineQuantities) !== 1.0)) {
            $identity[] = ['quantities', $lineQuantities];
            $names[] = (string)__('Total quantity %1', array_sum($lineQuantities));
        }
        if ($optionIdentity) {
            $identity[] = ['options', $optionIdentity];
            array_push($names, ...$optionLabels);
        }
        if ($safeOptions) {
            $buyRequest['options'] = $safeOptions;
        }
        if ($taxIncluded) {
            $identity[] = ['catalog_tax_included'];
        }
        $selection = $this->selection($request, $quantity, $lineQuantities, $customOptions);
        ksort($skuQuantities, SORT_STRING);
        return new Offer(
            $productId,
            $selection,
            hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            implode(' — ', $names),
            $salable,
            $visible && is_finite($price) && $price >= 0 ? number_format($price, 4, '.', '') : null,
            $currency,
            $url,
            $skuQuantities,
            array_map('strval', array_keys($skuQuantities)),
            $taxIncluded,
            $buyRequest
        );
    }

    /**
     * Store the validated selection in the same format the resolver accepts.
     *
     * @param Selection $request
     * @param float|null $quantity
     * @param array $lineQuantities
     * @param array $options
     * @return array
     */
    private function selection(Selection $request, ?float $quantity, array $lineQuantities, array $options): array
    {
        if ($request->legacy) {
            return $request->picks;
        }
        $result = ['pick' => $request->picks];
        if ($quantity !== null) {
            $result['qty'] = $quantity;
        }
        if ($lineQuantities) {
            $result['quantities'] = $lineQuantities;
        }
        if ($options) {
            $result['options'] = $options;
        }
        if ($request->giftCardAmount !== null) {
            $result['giftcard_amount'] = $request->giftCardAmount;
        }
        return $result;
    }

    /**
     * Validate an adapter offer against the current catalog and access context.
     *
     * @param Product $parent
     * @param array $selection
     * @param int $groupId
     * @param int|null $customerId
     * @param string $currency
     * @param bool $taxIncluded
     * @param string $url
     * @return Offer
     * @throws InvalidArgumentException
     */
    private function resolveAdapter(
        Product $parent,
        array $selection,
        int $groupId,
        ?int $customerId,
        string $currency,
        bool $taxIncluded,
        string $url
    ): Offer {
        $offer = $this->adapters[$parent->getTypeId()]->resolve($parent, $selection, $groupId, $customerId);
        if ($offer->productId !== (int)$parent->getId() || $offer->currency !== $currency
            || $offer->taxIncluded !== $taxIncluded || $offer->key === ''
            || ($offer->price !== null && !preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $offer->price))
        ) {
            throw new InvalidArgumentException('Invalid custom product alert offer.');
        }
        foreach ($offer->quantities as $sku => $quantity) {
            if ((string)$sku === '' || !is_numeric($quantity) || !is_finite((float)$quantity) || $quantity <= 0) {
                throw new InvalidArgumentException('Invalid custom product alert quantity.');
            }
        }
        return new Offer(
            $offer->productId,
            $offer->selection,
            hash(
                'sha256',
                json_encode([$offer->productId, $parent->getTypeId(), $offer->key, $taxIncluded], JSON_THROW_ON_ERROR)
            ),
            $offer->label,
            $offer->salable,
            $this->showsPrice($parent, $parent->getTypeInstance()->isComposite($parent)) ? $offer->price : null,
            $currency,
            $url,
            array_map('floatval', $offer->quantities),
            array_map('strval', array_keys($offer->quantities)),
            $taxIncluded,
            $offer->buyRequest
        );
    }

    /**
     * Check whether a component can be shown in the shopper's chooser.
     *
     * @param Product $product
     * @param int $groupId
     * @param int|null $customerId
     * @return bool
     */
    private function chooserAllowed(Product $product, int $groupId, ?int $customerId): bool
    {
        try {
            $this->access->priceAllowed($product, $groupId, $customerId);
        } catch (InvalidArgumentException) {
            return false;
        }
        return true;
    }

    /**
     * Check whether the offer may disclose its catalog price under access and MSRP rules.
     *
     * @param Product $product
     * @param bool $composite
     * @return bool
     */
    private function showsPrice(Product $product, bool $composite = false): bool
    {
        if (!$product->getData('product_alerts_show_price')) {
            return false;
        }
        if ($composite) {
            // The helper's composite fallback can load every child and checks siblings.
            return !$this->msrpConfig->isEnabled() || !$this->msrpModel->canApplyToProduct($product);
        }
        return !$this->msrp->canApplyMsrp($product);
    }

    /**
     * Describe the chooser group for a single variant or several grouped items.
     *
     * @param bool $configurable
     * @return array
     */
    private function associatedGroup(bool $configurable): array
    {
        return [
            'label' => (string)($configurable ? __('Choose a variant') : __('Choose your items')),
            'required' => true,
            'multiple' => !$configurable,
            'items' => [],
        ];
    }

    /**
     * Label a component by its shopper-facing name or variant attributes and SKU.
     *
     * @param Product $child
     * @param array $attributes
     * @param array $options Preloaded attribute labels keyed by attribute code and value.
     * @return string
     */
    private function associatedLabel(Product $child, array $attributes, array $options = []): string
    {
        $labels = [];
        foreach ($attributes as $attribute) {
            $value = $child->getData($attribute->getAttributeCode());
            $labels[] = $options[$attribute->getAttributeCode()][$value]
                ?? ($attribute->getSource()->getOptionText($value) ?: $value);
        }
        return ($labels ? implode(' / ', $labels) : $child->getName()) . ' · ' . $child->getSku();
    }

    /**
     * Build the variant identity and native checkout attributes from the selected child.
     *
     * @param Product $child
     * @param array $attributes
     * @return array The attribute identity entries and the native attribute value map.
     * @throws InvalidArgumentException
     */
    private function variantAttributes(Product $child, array $attributes): array
    {
        $identity = [];
        $selection = [];
        foreach ($attributes as $attribute) {
            $value = $child->getData($attribute->getAttributeCode());
            if (!(int)$value) {
                throw new InvalidArgumentException('The selected variant is missing an attribute.');
            }
            $id = $attribute->getId();
            $identity[] = [$id, $value];
            $selection[(int)$id] = (int)$value;
        }
        return [$identity, $selection];
    }

    /**
     * Build the chooser group for links sold separately.
     *
     * @param array $links
     * @return array
     */
    private function downloadGroup(array $links): array
    {
        $items = [];
        foreach ($links as $id => $link) {
            $items[$id] = (string)($link->getStoreTitle() ?: $link->getTitle());
        }
        return [
            'label' => (string)__('Choose your downloads'),
            'required' => true,
            'multiple' => true,
            'items' => $items,
        ];
    }

    /**
     * Fingerprint download content and access settings independently of link prices.
     *
     * @param array $links
     * @param int $storeId
     * @return array
     */
    private function downloadIdentity(array $links, int $storeId): array
    {
        ksort($links, SORT_NUMERIC);
        $identity = [];
        foreach ($links as $id => $link) {
            $shareable = (int)$link->getIsShareable();
            if ($shareable === Link::LINK_SHAREABLE_CONFIG) {
                $shareable = (int)$this->config->isSetFlag(
                    Link::XML_PATH_CONFIG_IS_SHAREABLE,
                    ScopeInterface::SCOPE_STORE,
                    $storeId
                );
            }
            $identity[$id] = hash('sha256', json_encode([
                (string)$link->getLinkType(),
                (string)$link->getLinkFile(),
                (string)$link->getLinkUrl(),
                (int)$link->getNumberOfDownloads(),
                $shareable,
            ], JSON_THROW_ON_ERROR));
        }
        return $identity;
    }

    /**
     * Load bundle option rules and the relevant selection rows.
     *
     * @param Product $product
     * @param array|null $ids Selected row IDs. A null value loads all choices for the chooser.
     * @param int $groupId
     * @param int|null $customerId
     * @return array Chooser groups and matching selection records keyed by selection ID.
     * @throws InvalidArgumentException
     */
    private function bundle(Product $product, ?array $ids, int $groupId, ?int $customerId): array
    {
        $type = $product->getTypeInstance();
        $groups = [];
        foreach ($type->getOptionsCollection($product) as $option) {
            $groups[(int)$option->getId()] = [
                'label' => (string)($option->getTitle() ?: $option->getDefaultTitle()),
                'required' => (bool)$option->getRequired(),
                'multiple' => in_array($option->getType(), ['checkbox', 'multi'], true),
                'items' => [],
            ];
        }
        if (!$groups || $ids === []) {
            throw new InvalidArgumentException('Choose the required bundle options.');
        }

        $type->setStoreFilter($product->getStoreId(), $product);
        $selections = $ids === null
            ? $type->getSelectionsCollection(array_keys($groups), $product)->addAttributeToSelect(['name', 'status'])
            : $type->getSelectionsByIds($ids, $product);
        $selections->setFlag('has_stock_status_filter', true);
        $parts = [];
        foreach ($selections as $part) {
            $optionId = (int)$part->getOptionId();
            if ((int)$part->getStatus() !== Status::STATUS_ENABLED || !isset($groups[$optionId])
                || ($ids === null && !$this->chooserAllowed($part, $groupId, $customerId))
            ) {
                continue;
            }
            $id = (int)$part->getSelectionId();
            $parts[$id] = $part;
            $amount = (float)$part->getSelectionQty() ?: 1.0;
            $groups[$optionId]['items'][$id] = $amount . ' × ' . $part->getName() . ' · ' . $part->getSku();
            $groups[$optionId]['quantities'][$id] = [
                'default' => $amount,
                'changeable' => (bool)$part->getSelectionCanChangeQty(),
            ];
        }
        return [$groups, $parts];
    }
}
