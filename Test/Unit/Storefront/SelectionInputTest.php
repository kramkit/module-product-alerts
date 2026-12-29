<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Storefront;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Catalog\Selection;
use KramKit\ProductAlerts\Model\Storefront\SelectionInput;
use PHPUnit\Framework\TestCase;

final class SelectionInputTest extends TestCase
{
    public function testNativeConfigurableInputKeepsOnlySelectedVariantAndEnumeratedOptions(): void
    {
        $input = new SelectionInput(new Choices());
        $selection = $input->fromProductPage('configurable', [
            'qty' => '2.5',
            'super_attribute' => [92 => '7', 93 => '14'],
            'options' => [3 => '31', 4 => 'Café', 5 => '2027-01-03', 6 => ['63', '61']],
        ], [], [
            3 => ['type' => 'radio', 'multiple' => false, 'items' => [31 => 'Red']],
            4 => ['type' => 'field', 'multiple' => false, 'items' => []],
            5 => ['type' => 'date', 'multiple' => false, 'items' => []],
            6 => ['type' => 'checkbox', 'multiple' => true, 'items' => [61 => 'First', 63 => 'Third']],
        ], static function (array $attributes): int {
            self::assertSame([92 => 7, 93 => 14], $attributes);
            return 101;
        });

        self::assertSame(['pick' => [101], 'qty' => '2.5', 'options' => [3 => 31, 6 => [61, 63]]], $selection);
    }

    public function testRejectsEnumeratedOptionValuesOwnedByAnotherOption(): void
    {
        $input = new SelectionInput(new Choices());
        $this->expectException(InvalidArgumentException::class);
        $input->fromProductPage('simple', ['options' => [4 => '31']], [], [
            3 => ['type' => 'drop_down', 'multiple' => false, 'items' => [31 => 'Red']],
            4 => ['type' => 'drop_down', 'multiple' => false, 'items' => [41 => 'Blue']],
        ]);
    }

    public function testPublicPickLinksAndNativeDownloadSelections(): void
    {
        $input = new SelectionInput(new Choices());
        self::assertSame(['pick' => [9]], $input->fromProductPage('downloadable', ['pick' => ['', '9']], [], []));
        self::assertSame(
            ['pick' => [8, 9]],
            $input->fromProductPage('downloadable', ['links' => ['9', '8']], [['items' => [8 => 'One', 9 => 'Two']]], [])
        );
    }

    public function testGroupedQuantitiesOmitZeroAndBlankItems(): void
    {
        $input = new SelectionInput(new Choices());
        $quantities = [5 => '0', 6 => '', 7 => '0.0000', 8 => '2.25', 9 => '1'];
        $expected = ['pick' => [8, 9], 'quantities' => [8 => '2.25', 9 => '1']];

        self::assertSame($expected, $input->fromProductPage('grouped', ['super_group' => $quantities, 'qty' => '1'], [], []));
        self::assertSame($expected, $input->fromChooser('grouped', ['quantities' => $quantities]));
    }

    public function testNativeBundleMapsQuantitiesToSelectedComponents(): void
    {
        $input = new SelectionInput(new Choices());
        $groups = [
            2 => ['multiple' => false, 'items' => [5 => 'First', 6 => 'Second']],
            3 => ['multiple' => true, 'items' => [7 => 'Third', 8 => 'Fourth']],
        ];
        $selection = $input->fromProductPage('bundle', [
            'qty' => '2',
            'bundle_option' => [2 => '5', 3 => [7 => '7', 8 => '8']],
            'bundle_option_qty' => [2 => '3', 3 => [7 => '4', 8 => '5', 9 => '0']],
        ], $groups, []);

        self::assertSame(['pick' => [5, 7, 8], 'quantities' => [5 => '3', 7 => '4', 8 => '5'], 'qty' => '2'], $selection);
        self::assertSame(
            ['pick' => [5], 'quantities' => [5 => '3']],
            $input->fromChooser('bundle', ['pick' => ['5'], 'quantities' => [5 => '3', 6 => '2']])
        );
    }

    public function testNativeBundleRejectsOptionFromAnotherGroup(): void
    {
        $input = new SelectionInput(new Choices());
        $this->expectException(InvalidArgumentException::class);
        $input->fromProductPage('bundle', ['bundle_option' => [2 => '5']], [
            2 => ['multiple' => false, 'items' => [4 => 'First']],
            3 => ['multiple' => false, 'items' => [5 => 'Second']],
        ], []);
    }

    public function testPersonalOptionsRoundTripThroughThePostReview(): void
    {
        $choices = new Choices();
        $input = new SelectionInput($choices);
        $options = [3 => "Café – 東京\n<example>", 4 => '2027-01-03T18:30', 5 => ['51', '52']];
        $draft = $input->fromChooser('simple', ['qty' => '2', 'options' => $options]);
        $encoded = $input->encode($draft);
        self::assertSame($draft, $input->fromChooser('simple', ['edit' => '1', 'selection' => $encoded]));
        $selection = new Selection($input->decode($encoded), $choices);
        self::assertSame($options, $selection->options);
        self::assertSame(2.0, $selection->quantity);
    }

    public function testGiftCardSupportsDefaultFixedAndOpenChoices(): void
    {
        $choices = new Choices();
        $input = new SelectionInput($choices);
        foreach (['' => null, '50' => 50.0, 'open' => 25.25] as $giftChoice => $expected) {
            $draft = $input->fromChooser('giftcard', ['giftcard_choice' => (string)$giftChoice, 'giftcard_amount' => '25.25']);
            self::assertSame($expected, (new Selection($draft, $choices))->giftCardAmount);
        }
        $this->expectException(InvalidArgumentException::class);
        $input->fromChooser('giftcard', ['giftcard_choice' => 'open', 'giftcard_amount' => '']);
    }
}
