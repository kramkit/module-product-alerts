<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Management;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\Mailer;
use KramKit\ProductAlerts\Model\Management\Editor;
use KramKit\ProductAlerts\Model\Management\Requests;
use KramKit\ProductAlerts\Model\Management\Scope;
use KramKit\ProductAlerts\Model\Management\View;
use KramKit\ProductAlerts\Model\Message;
use KramKit\ProductAlerts\Model\Rule\Evaluator;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class EditorTest extends TestCase
{
    public function testEditRotatesBothLinksAndRetainsOptIns(): void
    {
        $offer = $this->offer();
        $scope = new Scope(2, null, str_repeat('a', 64));
        $row = $this->row($scope);
        $requests = $this->createMock(Requests::class);
        $requests->expects($this->once())->method('update')->with(
            $scope,
            $row,
            $this->callback(static function (array $fields) use ($row): bool {
                return $fields['status'] === 'pending' && $fields['kind'] === 'target' && $fields['threshold'] === '17.9500'
                    && $fields['check_at'] === null && $fields['confirmed_at'] === null && $fields['reminded_at'] === null
                    && $fields['cancel_hash'] !== $row['cancel_hash'] && $fields['confirm_hash'] !== $row['confirm_hash'];
            })
        )->willReturn(true);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->once())->method('confirmation')->with(
            2,
            'shopper@example.com',
            'Slate planter',
            'Condition',
            $this->stringContains('confirm:'),
            $this->stringContains('cancel:'),
            $this->stringContains('manage:')
        );

        $result = $this->editor($offer, $requests, $mailer)->edit($scope, $row, [
            'kind' => 'target', 'threshold' => '17.95', 'review' => $offer->review(),
        ]);

        self::assertSame(4, $result['revision']);
        self::assertSame('pending', $result['status']);
        self::assertSame($row['remind'], $result['remind']);
        self::assertSame($row['tracking'], $result['tracking']);
    }

    public function testDuplicateConditionDoesNotSendConfirmation(): void
    {
        $offer = $this->offer();
        $scope = new Scope(2, null, str_repeat('a', 64));
        $requests = $this->createMock(Requests::class);
        $requests->expects($this->once())->method('update')->willThrowException(new DuplicateException('Duplicate'));
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects($this->never())->method('confirmation');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('You already have an alert for this condition and selection.');
        $this->editor($offer, $requests, $mailer)->edit($scope, $this->row($scope), [
            'kind' => 'target', 'threshold' => '17.95', 'review' => $offer->review(),
        ]);
    }

    public function testFailedConfirmationRestoresPreviousConditionWithNewRevision(): void
    {
        $offer = $this->offer();
        $scope = new Scope(2, null, str_repeat('a', 64));
        $row = $this->row($scope);
        $requests = $this->createMock(Requests::class);
        $calls = 0;
        $requests->expects($this->exactly(2))->method('update')->willReturnCallback(
            static function (Scope $writeScope, array $snapshot, array $fields) use (&$calls, $scope, $row): bool {
                if (++$calls === 1) {
                    self::assertSame($scope, $writeScope);
                    self::assertSame($row, $snapshot);
                    self::assertSame('pending', $fields['status']);
                } else {
                    self::assertNotSame($scope->cancelHash, $writeScope->cancelHash);
                    self::assertSame($snapshot['cancel_hash'], $writeScope->cancelHash);
                    self::assertSame(4, $snapshot['revision']);
                    self::assertSame('pending', $snapshot['status']);
                    self::assertSame('active', $fields['status']);
                    self::assertSame($scope->cancelHash, $fields['cancel_hash']);
                    self::assertSame($row['request_key'], $fields['request_key']);
                }
                return true;
            }
        );
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('confirmation')->willThrowException(new \RuntimeException('Unavailable'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('We could not send a confirmation email.');
        $this->editor($offer, $requests, $mailer)->edit($scope, $row, [
            'kind' => 'target', 'threshold' => '17.95', 'review' => $offer->review(),
        ]);
    }

    private function offer(): Offer
    {
        return new Offer(1, [], str_repeat('b', 64), 'Slate planter', true, '19.9500', 'EUR', '');
    }

    private function row(Scope $scope): array
    {
        return [
            'alert_id' => '10', 'status' => 'active', 'revision' => '3', 'kind' => 'drop', 'threshold' => null,
            'baseline' => '19.9500', 'recipient' => 'encrypted-value', 'tracking' => '1', 'remind' => '1',
            'cancel_hash' => $scope->cancelHash, 'confirm_hash' => null, 'request_key' => str_repeat('c', 64),
        ];
    }

    private function editor(Offer $offer, Requests $requests, Mailer $mailer): Editor
    {
        $alerts = $this->createStub(Alerts::class);
        $alerts->method('allow')->willReturn(true);
        $view = $this->createStub(View::class);
        $view->method('offer')->willReturn($offer);
        $view->method('choices')->willReturn(['drop', 'target', 'percent']);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn('shopper@example.com');
        $encryptor->method('hash')->willReturn(str_repeat('d', 64));
        $message = $this->createStub(Message::class);
        $message->method('condition')->willReturn('Condition');
        $message->method('url')->willReturnCallback(static fn(string $action, string $token): string => "$action:$token");

        return new Editor(
            $alerts,
            $requests,
            $view,
            new Evaluator(),
            $this->createStub(CustomerRepositoryInterface::class),
            $encryptor,
            $mailer,
            $message,
            new NullLogger()
        );
    }
}
