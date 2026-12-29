<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Catalog\PurchaseOptions;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Value;
use PHPUnit\Framework\TestCase;

final class PurchaseOptionsTest extends TestCase
{
    public function testValidOptionsUseNativeQuoteCodesAndKeepTextOutOfReturnRequest(): void
    {
        $product = $this->createMock(Product::class);
        $selected = $this->createStub(Value::class);
        $selected->method('getOptionTypeId')->willReturn(12);
        $selected->method('getTitle')->willReturn('Azure');
        $product->method('getOptions')->willReturn([
            $this->option(9, 'Finish', 'drop_down', true, [$selected]),
            $this->option(7, 'Engraving', 'area', true),
            $this->option(17, 'Collection time', 'date_time', true),
        ]);
        $custom = [];
        $product->expects(self::exactly(4))->method('addCustomOption')->willReturnCallback(
            static function (string $code, string $value) use (&$custom, $product): Product {
                $custom[$code] = $value;
                return $product;
            }
        );
        [$values, $labels, $returnRequest, $identity] = (new PurchaseOptions(new Choices()))->apply(
            $product,
            [9 => '12', 7 => " Café\r\n東京 ", 17 => '2028-02-29T13:30']
        );

        self::assertSame([7 => "Café\n東京", 9 => 12, 17 => '2028-02-29T13:30'], $values);
        self::assertSame(['Finish · Azure', 'Engraving', 'Collection time'], $labels);
        self::assertSame([9 => 12], $returnRequest);
        self::assertSame(['area', "Café\n東京"], $identity[7]);
        self::assertSame([
            'option_9' => '12',
            'option_7' => "Café\n東京",
            'option_17' => '2028-02-29 13:30:00',
            'option_ids' => '9,7,17',
        ], $custom);
    }

    public function testRequiredFileCannotBecomeAnAlertWithoutAPurchasableSelection(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getOptions')->willReturn([$this->option(4, 'Artwork', 'file', true)]);

        $this->expectException(InvalidArgumentException::class);
        (new PurchaseOptions(new Choices()))->apply($product, []);
    }

    private function option(int $id, string $title, string $type, bool $required, array $values = []): Option
    {
        $option = $this->createStub(Option::class);
        $option->method('getId')->willReturn($id);
        $option->method('getTitle')->willReturn($title);
        $option->method('getType')->willReturn($type);
        $option->method('getIsRequire')->willReturn($required);
        $option->method('getValues')->willReturn($values);
        return $option;
    }
}
