<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Integration;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use Magento\Bundle\Api\ProductLinkManagementInterface;
use Magento\Catalog\Api\Data\ProductCustomOptionInterfaceFactory;
use Magento\Catalog\Api\ProductCustomOptionRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/** Run against an isolated, indexed CatalogFixture install with an unsaved control quote. */
final class CatalogChecks
{
    private const STORE_ID = 2;
    private const GROUP_ID = 0;

    public function __construct(private readonly ObjectManagerInterface $om)
    {
    }

    /** @return array<string, array{price: string, currency: string, quantities: array}> */
    public function verify(array $ids): array
    {
        $stores = $this->om->get(StoreManagerInterface::class);
        $previous = $stores->getStore()->getId();
        $stores->setCurrentStore(self::STORE_ID);
        try {
            $catalog = $this->om->get(Catalog::class);
            $products = $this->om->get(ProductRepositoryInterface::class);
            foreach (['simple', 'virtual', 'downloadable', 'grouped', 'bundle'] as $type) {
                $fixture = $products->getById($ids[$type], false, self::STORE_ID, true);
                $this->expect(str_starts_with($fixture->getSku(), 'kk-alert-fixture-'), 'Synthetic fixture required for ' . $type);
            }
            $result['simple'] = $this->checkSimple($catalog, $ids['simple']);
            $result['virtual'] = $this->compareQuote($catalog, $ids['virtual'], ['qty' => '3']);
            $result['configurable'] = $this->checkConfigurable($catalog, $ids['configurable'], $ids['simple']);
            $result['grouped'] = $this->compareQuote($catalog, $ids['grouped'], [
                'pick' => [$ids['virtual'], $ids['simple']],
                'quantities' => [$ids['simple'] => '2', $ids['virtual'] => '3'],
            ]);
            $this->expect(count($result['grouped']['quantities']) === 2, 'Grouped subtotal must use two distinct SKUs.');
            $this->compareQuote(
                $catalog,
                $ids['grouped'],
                ['pick' => [$ids['simple']]],
                ['super_group' => [$ids['simple'] => 1, $ids['virtual'] => 0]]
            );
            $this->invalid(fn() => $catalog->resolve($ids['grouped'], [$ids['downloadable']], self::GROUP_ID));

            $download = $catalog->load($ids['downloadable'], self::GROUP_ID);
            $links = array_keys($catalog->groups($download)[0]['items']);
            $this->expect(count($links) >= 2, 'Two separately priced download links are required.');
            $this->invalid(fn() => $catalog->resolve($ids['downloadable'], [], self::GROUP_ID));
            $this->invalid(fn() => $catalog->resolve($ids['downloadable'], [max($links) + 1], self::GROUP_ID));
            $result['downloadable'] = $this->compareQuote($catalog, $ids['downloadable'], [
                'pick' => $links,
                'qty' => '2',
            ]);
            $result['bundle'] = $this->checkBundle($catalog, $ids['bundle']);
            $result['custom_option'] = $this->checkOption($catalog, $ids['simple']);

            return $result;
        } finally {
            $stores->setCurrentStore($previous);
        }
    }

    private function checkSimple(Catalog $catalog, int $id): array
    {
        $product = $catalog->load($id, self::GROUP_ID);
        $sku = $product->getSku();
        $stocks = $this->om->get(StockRegistryInterface::class);
        $original = clone $stocks->getStockItem($id);
        $stock = clone $original;
        $stock->setUseConfigMinSaleQty(false)->setMinSaleQty(3)
            ->setUseConfigEnableQtyInc(false)->setEnableQtyIncrements(true)
            ->setUseConfigQtyIncrements(false)->setQtyIncrements(2)
            ->setUseConfigManageStock(false)->setManageStock(1)
            ->setUseConfigBackorders(false)->setBackorders(0);
        $storage = $this->om->get(StockRegistryStorage::class);
        $stocks->updateStockItemBySku($sku, $stock);
        try {
            $storage->clean();
            $this->invalid(fn() => $catalog->resolve($id, ['qty' => '2'], self::GROUP_ID));
            $this->invalid(fn() => $catalog->resolve($id, ['qty' => '3'], self::GROUP_ID));
            $offer = $catalog->resolve($id, ['pick' => []], self::GROUP_ID);
            $this->expect($offer->quantities === [$sku => 4.0], 'Default quantity must round to the next allowed increment.');
            $result = $this->compareQuote($catalog, $id, $offer->selection);
            $unavailable = $catalog->resolve($id, ['qty' => '102'], self::GROUP_ID);
            $this->expect(!$unavailable->salable && $unavailable->price !== null, 'Insufficient stock must retain the exact price baseline.');
            return $result;
        } finally {
            $stocks->updateStockItemBySku($sku, $original);
            $storage->clean();
        }
    }

    private function checkConfigurable(Catalog $catalog, int $id, int $unrelated): array
    {
        $product = $catalog->load($id, self::GROUP_ID);
        $this->invalid(fn() => $catalog->resolve($id, [$unrelated], self::GROUP_ID));
        foreach (array_keys($catalog->groups($product)[0]['items']) as $child) {
            $offer = $catalog->resolve($id, ['pick' => [$child]], self::GROUP_ID);
            if ($offer->salable && $offer->price !== null) {
                return $this->compareQuote($catalog, $id, $offer->selection);
            }
        }
        throw new RuntimeException('The configurable fixture requires a purchasable variant.');
    }

    private function checkBundle(Catalog $catalog, int $id): array
    {
        $product = $catalog->load($id, self::GROUP_ID);
        $sku = $product->getSku();
        $management = $this->om->get(ProductLinkManagementInterface::class);
        $groups = $catalog->groups($product);
        $selections = [];
        foreach ($groups as $group) {
            $selections[] = (int)array_key_first($group['items']);
        }
        $this->expect(count($selections) === 2 && min($selections) > 0, 'Two required bundle options are needed.');
        $this->invalid(fn() => $catalog->resolve($id, [$selections[0]], self::GROUP_ID));
        $this->invalid(fn() => $catalog->resolve($id, [
            'pick' => $selections,
            'quantities' => [$selections[0] => '3'],
        ], self::GROUP_ID));

        $links = $management->getChildren($sku);
        foreach ($links as $link) {
            if ((int)$link->getId() !== $selections[0]) {
                continue;
            }
            $original = clone $link;
            $link->setCanChangeQuantity(1);
            $management->saveChild($sku, $link);
            try {
                $result = $this->compareQuote($catalog, $id, [
                    'pick' => $selections,
                    'qty' => '2',
                    'quantities' => [$selections[0] => '3'],
                ]);
                $this->expect($result['quantities'][$link->getSku()] === 6.0, 'Bundle component quantity must include all bundles.');
                return $result;
            } finally {
                $management->saveChild($sku, $original);
            }
        }
        throw new RuntimeException('The selected bundle link could not be found.');
    }

    private function checkOption(Catalog $catalog, int $id): array
    {
        $products = $this->om->get(ProductRepositoryInterface::class);
        $original = $products->getById($id, true, 0, true);
        $fixture = clone $original;
        $options = $this->om->get(ProductCustomOptionRepositoryInterface::class);
        $option = $this->om->get(ProductCustomOptionInterfaceFactory::class)->create();
        $option->setProductSku($fixture->getSku())->setTitle('Fixture engraving')->setType('field')
            ->setIsRequire(false)->setPrice(2.50)->setPriceType('fixed')->setMaxCharacters(20);
        $fixture->setOptions([$option]);
        $fixture->setCanSaveCustomOptions(true);
        $saved = $products->save($fixture);
        $storedOptions = $saved->getOptions();
        try {
            $this->expect(count($storedOptions ?? []) === 1, 'The fixture engraving was not saved.');
            $optionId = (int)reset($storedOptions)->getOptionId();
            $this->invalid(fn() => $catalog->resolve(
                $id,
                ['options' => [$optionId => str_repeat('é', 21)]],
                self::GROUP_ID
            ));
            $base = $catalog->resolve($id, ['qty' => '2'], self::GROUP_ID);
            $result = $this->compareQuote(
                $catalog,
                $id,
                ['qty' => '2', 'options' => [$optionId => 'Café 東京']],
                ['options' => [$optionId => 'Café 東京']]
            );
            $this->expect(
                $base->price !== null && abs((float)$result['price'] - (float)$base->price - 5.0) < 0.0001,
                'The optional engraving surcharge must apply per unit.'
            );
            return $result;
        } finally {
            foreach ($storedOptions ?? [] as $storedOption) {
                $options->delete($storedOption);
            }
            $original->setOptions([]);
            $original->setCanSaveCustomOptions(true);
            $products->save($original);
        }
    }

    private function compareQuote(Catalog $catalog, int $id, array $selection, array $quoteOptions = []): array
    {
        $offer = $catalog->resolve($id, $selection, self::GROUP_ID);
        $this->expect($offer->salable, 'Offer must be purchasable for ' . $offer->label);
        $this->expect($offer->price !== null, 'Offer must have a visible price for ' . $offer->label);
        $roundTrip = $catalog->resolve($id, json_decode(json_encode($offer->selection, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR), self::GROUP_ID);
        $this->expect($offer->review() === $roundTrip->review(), 'Persisted selection must resolve to the same offer.');
        $this->expect($offer->quantities === $roundTrip->quantities, 'Persisted SKU quantities must match.');
        $this->assertQuote($offer, $quoteOptions);
        return ['price' => $offer->price, 'currency' => $offer->currency, 'quantities' => $offer->quantities];
    }

    private function assertQuote(Offer $offer, array $quoteOptions): void
    {
        $stores = $this->om->get(StoreManagerInterface::class);
        $store = $stores->getStore(self::STORE_ID);
        $quote = $this->om->get(QuoteFactory::class)->create();
        $quote->setStore($store)->setCustomerGroupId(self::GROUP_ID)->setCustomerIsGuest(true);
        $this->expect($offer->currency === $store->getBaseCurrencyCode(), 'Comparison must use website base currency.');

        $product = $this->om->get(ProductRepositoryInterface::class)->getById($offer->productId, false, self::STORE_ID, true);
        $product->setCustomerGroupId(self::GROUP_ID);
        $added = $quote->addProduct($product, new DataObject($quoteOptions + $offer->buyRequest));
        $this->expect($added instanceof Item, 'Magento cart rejected ' . $offer->label . (is_string($added) ? ' · ' . $added : ''));
        $quote->getBillingAddress()->setCountryId('US')->setPostcode('10001');
        $quote->getShippingAddress()->setCountryId('US')->setPostcode('10001');
        $quote->collectTotals();
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();
        $quotePrice = (float)($offer->taxIncluded ? $address->getBaseSubtotalTotalInclTax() : $quote->getBaseSubtotal());
        $this->expect(
            abs((float)$offer->price - $quotePrice) < 0.011,
            'Catalog subtotal ' . $offer->price . ' differs from Magento raw subtotal ' . $quotePrice . ' for ' . $offer->label
        );
    }

    private function invalid(callable $operation): void
    {
        try {
            $operation();
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Invalid catalog selection was accepted.');
    }

    private function expect(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}
