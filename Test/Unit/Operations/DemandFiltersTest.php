<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Operations;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Operations\DemandFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemandFiltersTest extends TestCase
{
    public function testInternationalExactSkuAndDateCohort(): void
    {
        $validator = new DemandFilters();
        $filters = $validator->fromInput([
            'website_id' => '2', 'store_id' => '6', 'product_id' => '45',
            'sku' => 'BLÜ-100', 'variant_sku' => 'BLÜ-100?Wide', 'kind' => 'target',
            'status' => 'paused', 'reason' => 'above_target', 'age_min' => '0', 'age_max' => '12',
            'from' => '2028-02-29', 'to' => '2028-02-29', 'p' => '2',
        ]);
        self::assertSame([
            'website_id' => 2, 'store_id' => 6, 'product_id' => 45,
            'sku' => 'BLÜ-100', 'variant_sku' => 'BLÜ-100?Wide', 'kind' => 'target',
            'status' => 'paused', 'reason' => 'above_target', 'from' => '2028-02-29',
            'to' => '2028-02-29', 'age_min' => 0, 'age_max' => 12, 'p' => 2,
        ], $filters);
        self::assertSame(['2028-02-29 00:00:00', '2028-03-01 00:00:00'], $validator->dateBounds($filters));
        self::assertSame('active', $validator->fromInput([])['status']);
        self::assertSame('uncertain', $validator->fromInput(['status' => 'uncertain'])['status']);
    }

    #[DataProvider('invalidFilters')]
    public function testInvalidFiltersCannotSilentlyBroadenReport(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DemandFilters())->fromInput($input);
    }

    public static function invalidFilters(): array
    {
        return [
            [['website_id' => ['7']]], [['status' => 'made_up']], [['from' => '2027-02-29']],
            [['from' => '2026-12-28', 'to' => '2026-12-27']], [['age_max' => 5, 'age_min' => 6]],
            [['age_max' => '-1']], [['product_id' => '4.2']], [['variant_sku' => str_repeat('á', 65)]],
        ];
    }
}
