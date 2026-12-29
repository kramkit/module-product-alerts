<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use KramKit\ProductAlerts\Model\Catalog\Access;
use KramKit\ProductAlerts\Model\Catalog\Availability;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Catalog\GiftCard;
use KramKit\ProductAlerts\Model\Catalog\PurchaseOptions;
use KramKit\ProductAlerts\Model\Catalog\Quantity;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Url;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForSkuInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Msrp\Helper\Data as Msrp;
use Magento\Msrp\Model\Config as MsrpConfig;
use Magento\Msrp\Model\Msrp as MsrpModel;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

final class CatalogOfferTest extends TestCase
{
    public function testUnavailableVariantKeepsItsPriceWithoutInvokingStockFilteredPurchaseLookup(): void
    {
        $source = $this->createStub(AbstractSource::class);
        $source->method('getOptionText')->willReturn('Small');
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getId')->willReturn(4);
        $attribute->method('getAttributeCode')->willReturn('size');
        $attribute->method('getSource')->willReturn($source);

        $type = $this->createMock(Configurable::class);
        $type->expects(self::once())->method('getParentIdsByChild')->with(15)->willReturn([17]);
        $type->method('getUsedProductAttributes')->willReturn([$attribute]);
        $type->expects(self::never())->method('getProductByAttributes');

        $parent = $this->product(17, 'configurable', 'COAT');
        $parent->method('getTypeInstance')->willReturn($type);
        $parent->expects(self::once())->method('getFinalPrice')->with(1.0)->willReturn(49.95);
        $parent->expects(self::once())->method('addCustomOption')
            ->with('simple_product', '15', self::isInstanceOf(Product::class));
        $url = $this->createStub(Url::class);
        $url->method('getUrlInStore')->willReturn('https://example.test/coat');
        $parent->method('getUrlModel')->willReturn($url);

        $child = $this->product(15, 'simple', 'COAT-S');
        $child->setData('size', 19);
        $child->expects(self::never())->method('addCustomOption');
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturnCallback(static fn(int $id) => $id === 17 ? $parent : $child);

        $availability = $this->createMock(Availability::class);
        $availability->expects(self::once())->method('check')->with('site', ['COAT-S' => 1.0])->willReturn(false);
        $quantity = $this->createStub(Quantity::class);
        $quantity->method('enabled')->willReturn(true);
        $quantity->method('resolve')->willReturn(1.0);
        $access = $this->createStub(Access::class);
        $access->method('priceAllowed')->willReturn(true);
        $choices = new Choices();
        $catalog = new Catalog(
            $products,
            $this->createStub(CollectionFactory::class),
            $this->stores(),
            $availability,
            $choices,
            new GiftCard(),
            $this->createStub(Msrp::class),
            $quantity,
            new PurchaseOptions($choices),
            $access,
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(MsrpConfig::class),
            $this->createStub(MsrpModel::class),
            $this->createStub(IsSourceItemManagementAllowedForSkuInterface::class),
            $this->createStub(StockStateInterface::class),
            $this->createStub(\KramKit\ProductAlerts\Model\Catalog\ConfigurableParent::class)
        );

        $offer = $catalog->resolve(17, ['pick' => [15]], 0);

        self::assertFalse($offer->salable);
        self::assertSame('49.9500', $offer->price);
        self::assertSame(['COAT-S' => 1.0], $offer->quantities);
        self::assertSame([4 => 19], $offer->buyRequest['super_attribute']);
    }

    public static function cardTypes(): array
    {
        return [
            'virtual' => [0, false],
            'physical' => [1, true],
            'combined' => [2, true],
        ];
    }

    /** Exercise the contract with a product double. No Commerce classes are installed by this test. */
    #[\PHPUnit\Framework\Attributes\DataProvider('cardTypes')]
    public function testCardTypeAndDenominationArePartOfTheSelection(int $type, bool $managesSources): void
    {
        $card = $this->product(77, 'giftcard', 'CARD');
        $card->expects(self::never())->method('addCustomOption');
        $card->setData('giftcard_type', $type);
        $card->setData('giftcard_amounts', [
            ['website_id' => 0, 'value' => 50],
            ['website_id' => 2, 'website_value' => 22],
            ['website_id' => 1, 'value' => 1],
        ]);
        $card->setData('allow_open_amount', true);
        $card->setData('open_amount_min', 15);
        $card->setData('open_amount_max', 40);
        $url = $this->createStub(Url::class);
        $url->method('getUrlInStore')->willReturn('https://example.test/card');
        $card->method('getUrlModel')->willReturn($url);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturn($card);
        $inventory = $this->createStub(IsSourceItemManagementAllowedForSkuInterface::class);
        $inventory->method('execute')->willReturn($managesSources);
        $availability = $this->createStub(Availability::class);
        $availability->method('check')->willReturn(true);
        $stock = $this->createStub(StockStateInterface::class);
        $stock->method('checkQuoteItemQty')->willReturn(new \Magento\Framework\DataObject(['has_error' => false]));
        $quantity = $this->createStub(Quantity::class);
        $quantity->method('resolve')->willReturn(2.0);
        $access = $this->createStub(Access::class);
        $access->method('priceAllowed')->willReturn(true);
        $choices = new Choices();
        $catalog = new Catalog(
            $products,
            $this->createStub(CollectionFactory::class),
            $this->stores(),
            $availability,
            $choices,
            new GiftCard(),
            $this->createStub(Msrp::class),
            $quantity,
            new PurchaseOptions($choices),
            $access,
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(MsrpConfig::class),
            $this->createStub(MsrpModel::class),
            $inventory,
            $stock,
            $this->createStub(\KramKit\ProductAlerts\Model\Catalog\ConfigurableParent::class)
        );

        $minimum = $catalog->resolve(77, ['qty' => 2], 0);
        self::assertSame('30.0000', $minimum->price);
        $fixed = $catalog->resolve(77, ['qty' => 2, 'giftcard_amount' => 22], 0);
        self::assertTrue($fixed->salable);
        self::assertSame('44.0000', $fixed->price);
        self::assertSame(['qty' => 2.0], $fixed->buyRequest);
        self::assertNotSame($minimum->key, $fixed->key);
        self::assertSame($fixed->key, $catalog->resolve(77, $fixed->selection, 0)->key);
        self::assertSame('80.0000', $catalog->resolve(77, ['qty' => 2, 'giftcard_amount' => 40], 0)->price);
        $card->setData('giftcard_type', ($type + 1) % 3);
        self::assertNotSame($fixed->key, $catalog->resolve(77, $fixed->selection, 0)->key);
        $this->expectException(\InvalidArgumentException::class);
        $catalog->resolve(77, ['qty' => 2, 'giftcard_amount' => 1], 0);
    }

    private function product(int $id, string $type, string $sku): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([
            'getId', 'getTypeId', 'getWebsiteIds', 'getName', 'getStatus', 'getVisibility', 'getSku',
            'isSalable', 'getTypeInstance', 'getFinalPrice', 'getUrlModel', 'getOptions', 'addCustomOption',
        ])->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getWebsiteIds')->willReturn([2]);
        $product->method('getName')->willReturn('Coat');
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn(4);
        $product->method('getSku')->willReturn($sku);
        $product->method('isSalable')->willReturn(true);
        return $product;
    }

    private function stores(): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('isActive')->willReturn(true);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(2);
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $website = $this->createStub(Website::class);
        $website->method('getCode')->willReturn('site');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $stores->method('getWebsite')->willReturn($website);
        return $stores;
    }
}
