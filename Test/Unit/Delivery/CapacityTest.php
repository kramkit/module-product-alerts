<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Delivery;

use KramKit\ProductAlerts\Model\Delivery\Capacity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityTest extends TestCase
{
    public function testPhysicalCapacityAccountsForThresholdBufferAndRatio(): void
    {
        $capacity = new Capacity();
        $policy = ['physical' => true, 'buffer' => 2.0, 'ratio' => 0.5];
        self::assertSame(3.0, $capacity->available(10, -2, 6, $policy, false));
        self::assertSame(0.0, $capacity->available(10, -2, 6.01, $policy, false));
        self::assertSame(4.0, $capacity->available(10, 3, 1, $policy, false));
    }

    public function testBackordersAreUnlimitedOnlyWithoutPhysicalPolicyOrBuffer(): void
    {
        $capacity = new Capacity();
        self::assertSame(PHP_FLOAT_MAX, $capacity->available(0, 0, 1, ['physical' => false, 'buffer' => 0, 'ratio' => 1], true));
        self::assertSame(0.0, $capacity->available(0, 0, 1, ['physical' => false, 'buffer' => 1, 'ratio' => 1], true));
        self::assertSame(0.0, $capacity->available(0, 0, 1, ['physical' => true, 'buffer' => 0, 'ratio' => 1], true));
    }

    #[DataProvider('invalidQuantities')]
    public function testRejectsInvalidRequestedQuantity(float $quantity): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Capacity())->available(1, 0, $quantity, ['physical' => true, 'buffer' => 0, 'ratio' => 1], false);
    }

    public static function invalidQuantities(): array
    {
        return [[0.0], [-1.0], [INF], [NAN]];
    }
}
