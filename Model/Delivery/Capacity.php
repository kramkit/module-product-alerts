<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

class Capacity
{
    /**
     * Account for negative thresholds without counting backorders as physical stock.
     *
     * @param float $salable
     * @param float $threshold
     * @param float $required
     * @param array $policy
     * @param bool $backorders
     */
    public function available(float $salable, float $threshold, float $required, array $policy, bool $backorders): float
    {
        if ($required <= 0 || !is_finite($required)) {
            throw new \InvalidArgumentException('Invalid requested quantity.');
        }
        $physical = max(0.0, $salable + min(0.0, $threshold) - $policy['buffer']);
        if (!$policy['physical'] && $backorders && !$policy['buffer']) {
            return PHP_FLOAT_MAX;
        }
        return $physical + 0.0000001 < $required ? 0.0 : $physical * $policy['ratio'];
    }
}
