<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Catalog\GiftCard;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChoicesTest extends TestCase
{
    private const GROUPS = [
        ['required' => true, 'multiple' => false, 'items' => [10 => 'Small', 12 => 'Large']],
        ['required' => true, 'multiple' => true, 'items' => [15 => 'Café', 18 => '東京']],
        ['required' => false, 'multiple' => false, 'items' => [9 => 'Extra']],
    ];

    public function testCanonicalOrderAndEmptyOptionalInput(): void
    {
        $choices = new Choices();
        self::assertSame([10, 15, 18], $choices->validate(self::GROUPS, ['18', '10', '15', '']));
        self::assertSame([9, 12, 18], $choices->validate(self::GROUPS, [12, 9, 18]));
        self::assertSame([], $choices->validate([], []));
    }

    #[DataProvider('badSelections')]
    public function testInvalidChoices(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Choices())->validate(self::GROUPS, $values);
    }

    public static function badSelections(): array
    {
        return [
            [[]], [[10]], [[15]], [[10, 12, 15]], [[10, '15', 15]], [[10, 15, '97']],
            [['010', 18]], [[10.0, 18]], [[true, 10, 18]], [[[10], 15]], [[10, '18x']], [[10, 0]],
        ];
    }

    public function testNoForeignChildOnStandaloneProduct(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Choices())->validate([], [53]);
    }

    public function testEmptyOptionalBundleDoesNotBecomeAProductLevelWatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Choices())->validate([self::GROUPS[2]], ['']);
    }

    public function testWebsiteScopedGiftCardDenomination(): void
    {
        $gift = new GiftCard();
        $amounts = [
            ['website_id' => 0, 'value' => 50],
            ['website_id' => 2, 'value' => '20.00', 'website_value' => '25.00'],
            ['website_id' => 1, 'value' => '5.00'],
        ];
        self::assertSame(25.0, $gift->minimum($amounts, 2, false, null));
        self::assertSame(50.0, $gift->minimum($amounts, 3, false, null));
        self::assertSame(10.0, $gift->minimum($amounts, 2, true, '10.00'));
        self::assertNull($gift->minimum($amounts, 2, true, null));
        self::assertNull($gift->minimum([], 2, false, null));
    }

    public function testReviewIsInvalidatedByOfferChanges(): void
    {
        $offer = static fn(string $key, bool $available, ?string $price, string $currency): Offer =>
            new Offer(17, [10], $key, 'Café', $available, $price, $currency, 'https://example.test/item');
        $original = $offer('abc', false, '20.0000', 'EUR');
        self::assertSame('EUR 20', $original->formattedPrice());
        self::assertNotSame($original->review(), $offer('xyz', false, '20.0000', 'EUR')->review());
        self::assertNotSame($original->review(), $offer('abc', true, '20.0000', 'EUR')->review());
        self::assertNotSame($original->review(), $offer('abc', false, '19.9500', 'EUR')->review());
        self::assertNotSame($original->review(), $offer('abc', false, '20.0000', 'USD')->review());
        self::assertSame('', $offer('abc', false, null, 'EUR')->formattedPrice());
    }
}
