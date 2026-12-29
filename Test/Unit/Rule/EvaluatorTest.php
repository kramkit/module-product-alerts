<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Unit\Rule;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Rule\Evaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvaluatorTest extends TestCase
{
    public function testDecimalNormalization(): void
    {
        $rules = new Evaluator();
        self::assertSame('0.0000', $rules->decimal('000'));
        self::assertSame('1.2300', $rules->decimal('0001.23'));
        self::assertSame('9999999999999999.9999', $rules->decimal('9999999999999999.9999'));
        self::assertSame('0.0001', $rules->decimal('0.0001'));
    }

    #[DataProvider('invalidDecimals')]
    public function testInvalidDecimal(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Evaluator())->decimal($value);
    }

    public static function invalidDecimals(): array
    {
        return [
            [''], ['-1'], ['+1'], ['.1'], ['1.'], ['1e2'], [' 1'], ["1\n"],
            ['1,2'], ['0.00001'], ['10000000000000000'], ['NaN'],
        ];
    }

    #[DataProvider('invalidSubscriptions')]
    public function testInvalidSubscription(string $kind, string $baseline, ?string $threshold, bool $salable): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Evaluator())->validate($kind, $baseline, $threshold, $salable);
    }

    public static function invalidSubscriptions(): array
    {
        return [
            ['unknown', '10', null, false],
            ['stock', '0', null, true],
            ['stock', '0', '0', false],
            ['stock', '-1', null, false],
            ['drop', '0', null, true],
            ['drop', '10', '0', true],
            ['target', '0', '0', false],
            ['target', '10', null, true],
            ['target', '10', '10', true],
            ['target', '10', '11', true],
            ['target', '10', '-1', true],
            ['percent', '10', null, true],
            ['percent', '10', '0', true],
            ['percent', '10', '100.0001', true],
            ['percent', '10', '1.00001', true],
        ];
    }

    #[DataProvider('evaluations')]
    public function testEvaluation(
        string $kind,
        string $baseline,
        ?string $threshold,
        string $current,
        bool $salable,
        string $expected
    ): void {
        self::assertSame($expected, (new Evaluator())->evaluate($kind, $baseline, $threshold, $current, $salable));
    }

    public static function evaluations(): array
    {
        return [
            ['stock', '0', null, '0', false, 'unavailable'],
            ['stock', '0', null, '0', true, 'ready'],
            ['drop', '10', null, '10', true, 'unchanged'],
            ['drop', '10', null, '11', true, 'unchanged'],
            ['drop', '10', null, '9.9999', true, 'ready'],
            ['drop', '10', null, '0', true, 'ready'],
            ['drop', '10', null, '0', false, 'unavailable'],
            ['target', '10', '8', '8.0001', true, 'above_target'],
            ['target', '10', '8', '8', true, 'ready'],
            ['target', '10', '0', '0', true, 'ready'],
            ['percent', '100', '20', '80.0001', true, 'above_target'],
            ['percent', '100', '20', '80', true, 'ready'],
            ['percent', '100', '20', '79.9999', true, 'ready'],
            ['percent', '1', '100', '0', true, 'ready'],
            ['percent', '1', '100', '0.0001', true, 'above_target'],
            ['percent', '9999999999999999.9999', '50', '5000000000000000', true, 'above_target'],
            ['percent', '9999999999999999.9999', '50', '4999999999999999.9999', true, 'ready'],
            ['percent', '0.0001', '0.0001', '0.0001', true, 'above_target'],
            ['percent', '0.0001', '0.0001', '0', true, 'ready'],
            ['target', '10', '8', '1', false, 'unavailable'],
        ];
    }

    public function testInvalidCurrentIsRejectedEvenWhenUnavailable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Evaluator())->evaluate('stock', '0', null, '-1', false);
    }

    public function testEvaluationRejectsInvalidSubscription(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Evaluator())->evaluate('percent', '0', '10', '0', true);
    }

    public function testValidSubscriptionInputs(): void
    {
        $rules = new Evaluator();
        $rules->validate('stock', '0', null, false);
        $rules->validate('drop', '1', null, true);
        $rules->validate('target', '1', '0', true);
        $rules->validate('percent', '1', '100', true);
        $rules->validate('percent', '1', '0.0001', false);
        self::assertTrue(true);
    }
}
