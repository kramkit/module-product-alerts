<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use InvalidArgumentException;
use KramKit\ProductAlerts\Api\AccessDecision;
use KramKit\ProductAlerts\Api\AccessPolicyInterface;
use KramKit\ProductAlerts\Model\Catalog\Access;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase
{
    public function testUnknownSharedCatalogPolicyFailsClosed(): void
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturnCallback(
            static fn(string $module): bool => $module === 'Magento_SharedCatalog'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->access($modules)->priceAllowed($this->product(), 2, 31);
    }

    public function testPricePolicyReceivesExplicitCustomerAndStore(): void
    {
        $product = $this->product();
        $policy = $this->createMock(AccessPolicyInterface::class);
        $policy->expects(self::once())->method('evaluate')->with($product, 3, 2, 31)
            ->willReturn(new AccessDecision(true, true, false));
        $access = $this->access($this->createStub(Manager::class), ['example' => $policy]);

        self::assertFalse($access->priceAllowed($product, 2, 31));
    }

    public function testPolicyCanDenyAnOtherwiseVisibleOffer(): void
    {
        $policy = $this->createStub(AccessPolicyInterface::class);
        $policy->method('evaluate')->willReturn(new AccessDecision(true, false, false));
        $access = $this->access($this->createStub(Manager::class), ['example' => $policy]);

        $this->expectException(InvalidArgumentException::class);
        $access->priceAllowed($this->product(), 0, null);
    }

    private function access(Manager $modules, array $policies = []): Access
    {
        return new Access(
            $modules,
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(ObjectManagerInterface::class),
            $policies
        );
    }

    private function product(): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getStoreId')->willReturn(3);
        return $product;
    }
}
