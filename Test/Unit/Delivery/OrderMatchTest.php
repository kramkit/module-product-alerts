<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Delivery;

use KramKit\ProductAlerts\Model\Tracking\OrderMatch;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\TestCase;

final class OrderMatchTest extends TestCase
{
    public function testMatchesNormalizedSelectionAndCreditsNetAmount(): void
    {
        $item = $this->item(10, 2, ['super_attribute' => ['8' => '3']], 100, 10, 20, 2, 5, 1);
        $order = $this->order([$item]);
        $delivery = ['product_id' => 10, 'match_request' => json_encode(['qty' => 2, 'super_attribute' => [8 => 3]])];
        self::assertSame(67.0, (new OrderMatch())->amount($order, $delivery));
        $delivery['match_request'] = json_encode(['qty' => 3, 'super_attribute' => [8 => 3]]);
        self::assertNull((new OrderMatch())->amount($order, $delivery));
        $delivery['match_request'] = json_encode(['super_attribute' => [8 => 4]]);
        self::assertNull((new OrderMatch())->amount($order, $delivery));
    }

    public function testRejectsPersonalizedOptionsAndCanceledOrderCreditsZero(): void
    {
        $delivery = ['product_id' => 10, 'match_request' => '{}'];
        self::assertNull((new OrderMatch())->amount($this->order([$this->item(10, 1, ['options' => [1 => 'custom']])]), $delivery));
        self::assertSame(0.0, (new OrderMatch())->amount($this->order([$this->item(10, 1, [])], Order::STATE_CANCELED), $delivery));
    }

    public function testGroupRequiresEveryComponentFromTheSameParent(): void
    {
        $delivery = ['product_id' => 50, 'match_request' => json_encode(['super_group' => [10 => 2, 11 => 1]])];
        $one = $this->item(10, 2, ['product' => 50]);
        $two = $this->item(11, 1, ['product' => 50]);
        self::assertSame(200.0, (new OrderMatch())->amount($this->order([$one, $two]), $delivery));
        self::assertNull((new OrderMatch())->amount($this->order([$one]), $delivery));
        self::assertNull((new OrderMatch())->amount($this->order([$one, $this->item(11, 1, ['product' => 51])]), $delivery));
    }

    private function order(array $items, string $state = 'processing'): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getAllVisibleItems')->willReturn($items);
        $order->method('getState')->willReturn($state);
        return $order;
    }

    private function item(int $product, float $qty, array $input, float $total = 100, float $discount = 0, float $refunded = 0, float $discountRefunded = 0, float $price = 0, float $canceled = 0): Item
    {
        $item = $this->createStub(Item::class);
        $item->method('getProductId')->willReturn($product);
        $item->method('getQtyOrdered')->willReturn($qty);
        $item->method('getProductOptionByCode')->willReturn($input);
        $item->method('isChildrenCalculated')->willReturn(false);
        $item->method('getBaseRowTotal')->willReturn($total);
        $item->method('getBaseDiscountAmount')->willReturn($discount);
        $item->method('getBaseAmountRefunded')->willReturn($refunded);
        $item->method('getBaseDiscountRefunded')->willReturn($discountRefunded);
        $item->method('getBasePrice')->willReturn($price);
        $item->method('getQtyCanceled')->willReturn($canceled);
        return $item;
    }
}
