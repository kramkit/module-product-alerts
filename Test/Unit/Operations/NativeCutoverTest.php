<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Operations;

use KramKit\ProductAlerts\Console\Command\NativeCutoverCheck;
use KramKit\ProductAlerts\Model\Operations\NativeAudit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class NativeCutoverTest extends TestCase
{
    public function testDisabledFlagsStillRequireOperatorQueueConfirmation(): void
    {
        $report = $this->createStub(NativeAudit::class);
        $report->method('report')->willReturn([[
            'native_enabled_stores' => [], 'kramkit_enabled_stores' => [], 'default_store_id' => 7,
        ]]);
        $tester = new CommandTester(new NativeCutoverCheck($report));
        $args = ['website-id' => '2', 'channel' => 'price'];

        self::assertSame(Command::FAILURE, $tester->execute($args));
        self::assertStringContainsString('--confirm-native-drained', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute($args + ['--confirm-native-drained' => true]));
    }

    public function testNativeFlagStillBlocksCutoverAfterAttestation(): void
    {
        $report = $this->createStub(NativeAudit::class);
        $report->method('report')->willReturn([[
            'native_enabled_stores' => [8], 'kramkit_enabled_stores' => [], 'default_store_id' => 7,
        ]]);
        $tester = new CommandTester(new NativeCutoverCheck($report));

        self::assertSame(Command::FAILURE, $tester->execute([
            'website-id' => '2', 'channel' => 'stock', '--confirm-native-drained' => true,
        ]));
        self::assertStringContainsString('Disable native alerts', $tester->getDisplay());
    }
}
