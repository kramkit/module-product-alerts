<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Catalog;

use KramKit\ProductAlerts\Model\Alerts;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

final class AlertSkuIndexTest extends TestCase
{
    public function testSelectionQuantitiesAreUpsertedTogether(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertOnDuplicate')
            ->with('test_kramkit_product_alert_sku', [
                ['alert_id' => 12, 'sku' => 'MÜ-12', 'qty' => '1.5000'],
                ['alert_id' => 12, 'sku' => '25', 'qty' => '2.0000'],
            ], ['qty']);
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnCallback(static fn(string $name): string => 'test_' . $name);
        $alerts = new Alerts($resources, $this->createStub(EncryptorInterface::class));

        $alerts->index(12, []);
        $alerts->index(12, ['MÜ-12' => '1.5000', '25' => '2.0000']);
    }
}
