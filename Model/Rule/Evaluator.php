<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Rule;

use InvalidArgumentException;

class Evaluator
{
    /**
     * Normalize a nonnegative DECIMAL(20,4) without using floating point.
     *
     * @param string $value
     */
    public function decimal(string $value): string
    {
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,4}))?\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException('Expected a nonnegative decimal with at most four fractional digits.');
        }

        $integer = ltrim($parts[1], '0');
        if (strlen($integer) > 16) {
            throw new InvalidArgumentException('Decimal exceeds the DECIMAL(20,4) range.');
        }

        return ($integer === '' ? '0' : $integer) . '.' . str_pad($parts[2] ?? '', 4, '0');
    }

    /**
     * Validate a new subscription against the initial availability and price.
     *
     * @param string $kind
     * @param string $baseline
     * @param string|null $threshold
     * @param bool $salable
     */
    public function validate(string $kind, string $baseline, ?string $threshold, bool $salable): void
    {
        $baseline = $this->decimal($baseline);
        if (!in_array($kind, ['stock', 'drop', 'target', 'percent'], true)) {
            throw new InvalidArgumentException('Unknown alert kind.');
        }

        if ($kind === 'stock') {
            if ($salable || $threshold !== null) {
                throw new InvalidArgumentException('Stock alerts require an unavailable product and no threshold.');
            }
            return;
        }

        if (bccomp($baseline, '0', 4) <= 0) {
            throw new InvalidArgumentException('Price alerts require a positive baseline.');
        }

        if ($kind === 'drop') {
            if ($threshold !== null) {
                throw new InvalidArgumentException('Price drop alerts do not accept a threshold.');
            }
            return;
        }

        if ($threshold === null) {
            throw new InvalidArgumentException('A threshold is required.');
        }
        $threshold = $this->decimal($threshold);

        if ($kind === 'target' && bccomp($threshold, $baseline, 4) >= 0) {
            throw new InvalidArgumentException('The target must be below the baseline.');
        }
        if ($kind === 'percent' && (
            bccomp($threshold, '0', 4) <= 0 || bccomp($threshold, '100', 4) > 0
        )) {
            throw new InvalidArgumentException('The percentage must be greater than zero and at most 100.');
        }
    }

    /**
     * Evaluate the original condition against a fresh offer snapshot.
     *
     * @param string $kind
     * @param string $baseline
     * @param string|null $threshold
     * @param string $current
     * @param bool $salable
     */
    public function evaluate(
        string $kind,
        string $baseline,
        ?string $threshold,
        string $current,
        bool $salable
    ): string {
        // Stock subscriptions were created when the product was unavailable.
        $this->validate($kind, $baseline, $threshold, false);
        $baseline = $this->decimal($baseline);
        $current = $this->decimal($current);
        $threshold = $threshold === null ? null : $this->decimal($threshold);

        if (!$salable) {
            return 'unavailable';
        }
        if ($kind === 'stock') {
            return 'ready';
        }
        if ($kind === 'drop') {
            return bccomp($current, $baseline, 4) < 0 ? 'ready' : 'unchanged';
        }
        if ($kind === 'target') {
            return bccomp($current, $threshold, 4) <= 0 ? 'ready' : 'above_target';
        }

        // Compare exact products to avoid rounding a percentage at the boundary.
        $difference = bcsub($baseline, $current, 4);
        $actual = bcmul($difference, '100', 4);
        $required = bcmul($baseline, $threshold, 8);
        return bccomp($actual, $required, 8) >= 0 ? 'ready' : 'above_target';
    }
}
