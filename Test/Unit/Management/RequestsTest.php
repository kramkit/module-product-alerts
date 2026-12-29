<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Management;

use KramKit\ProductAlerts\Model\Management\Requests;
use KramKit\ProductAlerts\Model\Management\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class RequestsTest extends TestCase
{
    public function testAccountCancellationFiltersByStoreOwnerVersionAndState(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->once())->method('delete')->with(
            'alerts',
            $this->callback(static fn(array $where): bool => [
                'alert_id = CAST(? AS UNSIGNED)' => '18446744073709551615',
                'store_id = ?' => 2,
                'status = ?' => 'active',
                'revision = ?' => '7',
                'expires_at > ?' => $where['expires_at > ?'],
                'customer_id = ?' => 31,
            ] === $where)
        )->willReturn(1);

        self::assertTrue($this->requests($db)->remove(
            new Scope(2, 31, '18446744073709551615'),
            ['alert_id' => '18446744073709551615', 'revision' => '7', 'status' => 'active']
        ));
    }

    public function testGuestChangeRequiresNullOwnerAndMatchingLinkDigest(): void
    {
        $token = str_repeat('a', 64);
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->once())->method('update')->with(
            'alerts',
            ['status' => 'paused', 'revision' => 2],
            $this->callback(static fn(array $where): bool => [
                'alert_id = CAST(? AS UNSIGNED)' => '24',
                'store_id = ?' => 6,
                'status = ?' => 'active',
                'revision = ?' => '1',
                'expires_at > ?' => $where['expires_at > ?'],
                0 => 'customer_id IS NULL',
                'cancel_hash = ?' => hash('sha256', $token),
            ] === $where)
        )->willReturn(1);

        self::assertTrue($this->requests($db)->update(
            new Scope(6, null, $token),
            ['alert_id' => '24', 'revision' => '1', 'status' => 'active'],
            ['status' => 'paused']
        ));
    }

    public function testGuestLookupUsesBoundStoreAndNeverReadsAnAccountRow(): void
    {
        $token = str_repeat('a', 64);
        $conditions = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(static function (string $condition, $value = null) use (&$conditions, $select): Select {
            $conditions[$condition] = $value;
            return $select;
        });
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->expects($this->once())->method('fetchRow')->with($select)->willReturn(false);

        self::assertNull($this->requests($db)->find(new Scope(6, null, $token)));
        self::assertSame(6, $conditions['store_id = ?']);
        self::assertArrayHasKey('customer_id IS NULL', $conditions);
        self::assertSame(hash('sha256', $token), $conditions['cancel_hash = ?']);
    }

    private function requests(AdapterInterface $db): Requests
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('alerts');
        return new Requests($resource);
    }
}
