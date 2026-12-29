<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Operations;

use KramKit\ProductAlerts\Model\Demand;
use KramKit\ProductAlerts\Model\Operations\DemandFilters;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PHPUnit\Framework\TestCase;

final class DemandReportTest extends TestCase
{
    public function testDemandKeepsSeparateStatusTotalsAndReturnsOnlyPublicSelectionFields(): void
    {
        $db = $this->createMock(Mysql::class);
        $renderer = $this->createStub(SelectRenderer::class);
        $renderer->method('render')->willReturnCallback(
            static fn(Select $select): string => implode(' ', $select->getPart(Select::WHERE))
        );
        $db->method('select')->willReturnCallback(static fn(): Select => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(static function (string $text, mixed $value): string {
            $replacement = match (true) {
                $value instanceof Select => '(' . $value->assemble() . ')',
                is_array($value) => implode(', ', $value),
                default => (string)$value,
            };
            return str_replace('?', $replacement, $text);
        });
        $db->expects(self::once())->method('fetchPairs')->willReturnCallback(static function (Select $select): array {
            self::assertStringContainsString('sku = BLÜ-100?Wide', $select->assemble());
            self::assertStringNotContainsString('a.status = paused', $select->assemble());
            return ['paused' => 3, 'active' => 1, 'uncertain' => 1];
        });
        $db->expects(self::once())->method('fetchAssoc')->willReturn([
            45 => ['sku' => 'BLÜ-100', 'type_id' => 'bundle'],
        ]);
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $select): array {
                if (str_contains($select->assemble(), 'a.status = paused')) {
                    return [[
                        'store_id' => 6, 'product_id' => 45, 'kind' => 'stock', 'reason' => 'unavailable',
                        'selection' => '{"pick":[101,102],"_sealed":"opaque","options":{"text":"private"}}',
                        'sample_id' => 23, 'requests' => 3, 'oldest' => '2026-12-12 14:00:00',
                    ]];
                }
                return [['alert_id' => 23, 'sku' => 'BLÜ-100?Wide', 'qty' => '2.0000']];
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        $report = (new Demand($resource, new DemandFilters()))->report(0, [
            'website_id' => '2', 'store_id' => '6', 'sku' => 'BLÜ-100',
            'variant_sku' => 'BLÜ-100?Wide', 'status' => 'paused',
        ]);
        self::assertSame(['paused' => 3, 'active' => 1, 'uncertain' => 1], $report['totals']);
        self::assertSame([101, 102], $report['rows'][0]['option_ids']);
        self::assertSame([['sku' => 'BLÜ-100?Wide', 'qty' => '2.0000']], $report['rows'][0]['selection_skus']);
        self::assertArrayNotHasKey('selection', $report['rows'][0]);
        self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }
}
