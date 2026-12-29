<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Operations;

use KramKit\ProductAlerts\Model\Operations\NativePolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

final class NativePolicyTest extends TestCase
{
    public function testNativePriceFlagOnSiblingStoreBlocksPriceEvenWithNativeStockOff(): void
    {
        $current = $this->createStub(Store::class);
        $current->method('getId')->willReturn(2);
        $current->setData('website_id', 1);
        $sibling = $this->createStub(Store::class);
        $sibling->method('getId')->willReturn(7);
        $website = $this->createStub(Website::class);
        $website->method('getStores')->willReturn([2 => $current, 7 => $sibling]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($current);
        $stores->method('getWebsite')->willReturn($website);

        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            static fn(string $path, string $scope, int $id): bool =>
                $path === 'catalog/productalert/allow_price' && $scope === ScopeInterface::SCOPE_STORE && $id === 7
        );
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $policy = new NativePolicy($config, $stores, $modules);

        self::assertSame([7], $policy->enabledStores($website, 'price'));
        self::assertTrue($policy->conflicts(2, 'target'));
        self::assertFalse($policy->conflicts(2, 'stock'));
        self::assertTrue($policy->conflicts(0, 'stock'));
    }
}
