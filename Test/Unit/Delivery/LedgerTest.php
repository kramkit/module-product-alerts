<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Delivery;

use KramKit\ProductAlerts\Model\Delivery\Ledger;
use PHPUnit\Framework\TestCase;

final class LedgerTest extends TestCase
{
    public function testIntentIsDeterministicAndDistinguishesAlertAndRequest(): void
    {
        $ledger = (new \ReflectionClass(Ledger::class))->newInstanceWithoutConstructor();
        $row = ['alert_id' => 12, 'request_key' => 'request-a'];
        $intent = $ledger->intent($row);
        self::assertSame(hash('sha256', 'product-alert|12|request-a'), $intent);
        self::assertSame($intent, $ledger->intent($row + ['revision' => 3]));
        self::assertNotSame($intent, $ledger->intent(['alert_id' => 13, 'request_key' => 'request-a']));
        self::assertNotSame($intent, $ledger->intent(['alert_id' => 12, 'request_key' => 'request-b']));
    }
}
