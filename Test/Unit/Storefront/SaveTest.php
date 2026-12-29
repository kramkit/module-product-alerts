<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Storefront;

use KramKit\ProductAlerts\Controller\Alert\Save;
use KramKit\ProductAlerts\Model\Catalog\Choices;
use KramKit\ProductAlerts\Model\Storefront\SelectionInput;
use KramKit\ProductAlerts\Model\Subscribe;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class SaveTest extends TestCase
{
    private const INPUT = [
        'id' => '42', 'form_key' => 'test-key', 'consent' => '1', 'email' => 'shopper@example.test',
        'selection' => '{"pick":[43],"qty":2}', 'kind' => 'target', 'target' => '15.50',
        'review' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ];

    public static function invalidForms(): array
    {
        return [
            'invalid form key' => [[], false],
            'malformed form key' => [['form_key' => ['test-key']], true],
            'missing consent' => [['consent' => null], true],
            'malformed review' => [['review' => 'stale'], true],
            'two thresholds' => [['percent' => '25'], true],
            'malformed selection' => [['selection' => 'not a selection'], true],
        ];
    }

    #[DataProvider('invalidForms')]
    public function testInvalidFormCannotReachTheSubscriptionService(array $changes, bool $validKey): void
    {
        $subscribe = $this->createMock(Subscribe::class);
        $subscribe->expects(self::never())->method('request');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');
        $messages->expects(self::never())->method('addSuccessMessage');
        $this->submit($changes + self::INPUT, $validKey, $subscribe, $messages);
    }

    public function testValidTargetPreservesTheReviewedSelectionAndConsentFlags(): void
    {
        $subscribe = $this->createMock(Subscribe::class);
        $subscribe->expects(self::once())->method('request')->with(
            42, ['pick' => [43], 'qty' => 2], 'target', '15.50', self::INPUT['email'], self::INPUT['review'], true, false
        );
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addSuccessMessage');
        $messages->expects(self::never())->method('addErrorMessage');
        $this->submit(self::INPUT + ['remind' => '1'], true, $subscribe, $messages);
    }

    private function submit(array $post, bool $validKey, Subscribe $subscribe, ManagerInterface $messages): void
    {
        $http = $this->createStub(Http::class);
        $http->method('getPostValue')->willReturn($post);
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn($validKey);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')
            ->with('productalerts/alert/index', ['id' => 42, 'choose' => '1'])->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $controller = new Save(
            $http, $validator, $subscribe, $messages, $factory, new NullLogger(), new SelectionInput(new Choices())
        );
        self::assertSame($redirect, $controller->execute());
    }
}
