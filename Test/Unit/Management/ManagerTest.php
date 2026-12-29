<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Management;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Management\Editor;
use KramKit\ProductAlerts\Model\Management\Manager;
use KramKit\ProductAlerts\Model\Management\Requests;
use KramKit\ProductAlerts\Model\Management\Scope;
use KramKit\ProductAlerts\Model\Management\View;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ManagerTest extends TestCase
{
    public function testMalformedIdentifiersDoNotCreateScopes(): void
    {
        $manager = $this->manager($this->createStub(Requests::class));

        self::assertNull($manager->account(0, '33'));
        self::assertNull($manager->account(7, '033'));
        self::assertNull($manager->account(7, '18446744073709551616'));
        self::assertNull($manager->guest(str_repeat('a', 63)));
        self::assertNull($manager->guest(str_repeat('A', 64)));
    }

    public function testGuestScopeHashesTheRawToken(): void
    {
        $manager = $this->manager($this->createStub(Requests::class));
        $token = str_repeat('b', 64);
        $digest = hash('sha256', $token);

        $guest = $manager->guest($token);
        self::assertSame($digest, $guest->cancelHash);
        self::assertSame(4, $guest->storeId);
        self::assertNull($guest->customerId);
        self::assertSame(hash('sha256', $digest), $manager->guest($digest)->cancelHash);
    }

    public function testPauseUpdatesOnlyAuthorizedVersion(): void
    {
        $scope = new Scope(4, 7, '33');
        $row = ['alert_id' => '33', 'revision' => '5', 'status' => 'active', 'remind' => '1'];
        $requests = $this->createMock(Requests::class);
        $requests->expects($this->once())->method('find')->with($scope)->willReturn($row);
        $requests->expects($this->once())->method('update')->with($scope, $row, [
            'status' => 'paused', 'reason' => null, 'check_at' => null,
        ])->willReturn(true);

        $updated = $this->manager($requests)->change($scope, 5, 'pause');

        self::assertSame('paused', $updated['status']);
        self::assertSame(6, $updated['revision']);
        self::assertSame('1', $updated['remind']);
    }

    public function testStoreChangeRejectsMutationBeforeLookup(): void
    {
        $requests = $this->createMock(Requests::class);
        $requests->expects($this->never())->method('find');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This alert is unavailable.');
        $this->manager($requests)->change(new Scope(6, 7, '33'), 5, 'cancel');
    }

    public function testStaleRevisionCannotCancelAlert(): void
    {
        $requests = $this->createMock(Requests::class);
        $requests->method('find')->willReturn(['status' => 'paused', 'revision' => '6']);
        $requests->expects($this->never())->method('remove');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This alert has changed.');
        $this->manager($requests)->change(new Scope(4, 7, '33'), 5, 'cancel');
    }

    public function testReminderOptOutRetainsPriorReminderRecord(): void
    {
        $scope = new Scope(4, null, str_repeat('a', 64));
        $row = ['status' => 'active', 'revision' => '1', 'remind' => '1', 'reminded_at' => '2026-12-28 08:00:00'];
        $requests = $this->createMock(Requests::class);
        $requests->method('find')->willReturn($row);
        $requests->expects($this->once())->method('update')->with($scope, $row, ['remind' => 0])->willReturn(true);

        $updated = $this->manager($requests)->change($scope, 1, 'reminder', ['remind' => false]);

        self::assertSame(0, $updated['remind']);
        self::assertSame($row['reminded_at'], $updated['reminded_at']);
    }

    public function testClaimedNotificationCannotBePaused(): void
    {
        $requests = $this->createMock(Requests::class);
        $requests->method('find')->willReturn(['status' => 'sending', 'revision' => '6']);
        $requests->expects($this->never())->method('update');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This alert is unavailable.');
        $this->manager($requests)->change(new Scope(4, 7, '33'), 6, 'pause');
    }

    private function manager(Requests $requests): Manager
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $view = $this->createStub(View::class);
        $view->method('present')->willReturnArgument(0);
        $alerts = $this->createStub(Alerts::class);
        $alerts->method('allow')->willReturn(true);

        return new Manager(
            $stores,
            $requests,
            $view,
            $this->createStub(Editor::class),
            $alerts,
            $this->createStub(RemoteAddress::class)
        );
    }
}
