<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Operations;

use KramKit\ProductAlerts\Model\Operations\DeliveryReport;
use KramKit\ProductAlerts\Model\Operations\DemandFilters;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

final class DeliveryReviewTest extends TestCase
{
    public function testReviewOnlyChangesUncertainLedgerRowsAndRepeatedReviewIsHarmless(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $attempts = 0;
        $adapter->expects(self::exactly(2))->method('update')->willReturnCallback(
            static function (string $table, array $fields, array $where) use (&$attempts): int {
                self::assertSame('prefix_kramkit_product_alert_delivery', $table);
                self::assertSame(['status', 'updated_at'], array_keys($fields));
                self::assertSame('reviewed', $fields['status']);
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $fields['updated_at']);
                self::assertSame(['alert_id = ?' => 23, 'status = ?' => 'uncertain'], $where);
                return $attempts++ === 0 ? 1 : 0;
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturn('prefix_kramkit_product_alert_delivery');

        $report = new DeliveryReport($resource, new DemandFilters());
        self::assertFalse($report->review(0));
        self::assertTrue($report->review(23));
        self::assertFalse($report->review(23));
    }
}
