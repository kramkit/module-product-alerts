<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Catalog\GiftCard;
use KramKit\ProductAlerts\Model\Catalog\Quantity;
use KramKit\ProductAlerts\Model\Catalog\Selection;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectionTest extends TestCase
{
    public function testStructuredAndLegacySelectionsUseCanonicalIds(): void
    {
        $selection = new Selection([
            'pick' => ['9', '2', ''],
            'qty' => '3',
            'quantities' => [9 => '1.2500', 2 => '', 3 => '2'],
            'options' => [5 => [], 10 => 'Café – 東京'],
            'giftcard_amount' => '45.25',
        ], new Choices());

        self::assertSame([2, 9], $selection->picks);
        self::assertSame(3.0, $selection->quantity);
        self::assertSame(1.25, $selection->componentQuantity(9));
        self::assertNull($selection->componentQuantity(2));
        self::assertSame([10 => 'Café – 東京'], $selection->options);
        self::assertSame(45.25, $selection->giftCardAmount);
        self::assertFalse($selection->legacy);

        $legacy = new Selection(['9', '2', ''], new Choices());
        self::assertTrue($legacy->legacy);
        self::assertSame($selection->picks, $legacy->picks);
    }

    #[DataProvider('invalidInput')]
    public function testRejectsMalformedInput(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Selection($input, new Choices());
    }

    public static function invalidInput(): array
    {
        return [
            [['qty' => '1e2']],
            [['qty' => '-1']],
            [['qty' => '0']],
            [['qty' => '0.12345']],
            [['qty' => ['1']]],
            [['pick' => '4']],
            [['pick' => [4 => 1]]],
            [['quantities' => ['043' => '1']]],
            [['options' => 'test']],
            [['price' => '9.99']],
        ];
    }

    public function testMinimumRespectsDecimalIncrementsExactly(): void
    {
        $quantity = new Quantity(
            $this->createStub(StockRegistryInterface::class),
            $this->createStub(StockConfigurationInterface::class)
        );
        $rules = ['min' => 0.21, 'max' => 9.0, 'increment' => 0.1, 'decimal' => true];
        self::assertEqualsWithDelta(0.3, $quantity->minimum($rules), 0.00001);
        $quantity->validate(0.3, $rules);

        $this->expectException(InvalidArgumentException::class);
        $quantity->validate(0.31, $rules);
    }

    public function testGiftCardsValidateExactFixedAndOpenAmounts(): void
    {
        $gift = new GiftCard();
        $amounts = [
            ['website_id' => 0, 'value' => '50.00'],
            ['website_id' => 3, 'value' => '25.00', 'website_value' => '21.75'],
            ['website_id' => 7, 'value' => '8.00'],
        ];

        self::assertSame([10.0, 'minimum'], $gift->resolve($amounts, 3, true, 10, 100, null));
        self::assertSame([21.75, 'fixed'], $gift->resolve($amounts, 3, true, 10, 100, 21.75));
        self::assertSame([17.5, 'open'], $gift->resolve($amounts, 3, true, 10, 100, 17.5));
        $this->expectException(InvalidArgumentException::class);
        $gift->resolve($amounts, 3, true, 10, 100, 100.01);
    }
}
