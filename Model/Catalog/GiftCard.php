<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;

class GiftCard
{
    /**
     * Find the lowest configured denomination in the current website.
     *
     * @param array $amounts Configured fixed amounts.
     * @param int $websiteId
     * @param bool $open
     * @param mixed $minimum Configured minimum for an open amount.
     * @return float|null
     */
    public function minimum(array $amounts, int $websiteId, bool $open, mixed $minimum): ?float
    {
        $values = $this->values($amounts, $websiteId);
        if ($open) {
            $bound = $this->positive($minimum);
            if ($bound === null) {
                return null;
            }
            $values[] = $bound;
        }
        return $values ? min($values) : null;
    }

    /**
     * Recheck an explicit denomination or the lowest currently offered amount.
     *
     * @param array $amounts Configured fixed amounts.
     * @param int $websiteId
     * @param bool $open
     * @param mixed $minimum
     * @param mixed $maximum
     * @param float|null $requested
     * @return array{0:float,1:string} Amount and denomination type.
     * @throws InvalidArgumentException
     */
    public function resolve(
        array $amounts,
        int $websiteId,
        bool $open,
        mixed $minimum,
        mixed $maximum,
        ?float $requested
    ): array {
        $lower = $this->positive($minimum);
        $upper = $this->positive($maximum);
        $fixed = $this->values($amounts, $websiteId);
        $openValid = $open && $lower !== null && ($upper === null || $upper >= $lower);
        if ($requested === null) {
            $value = $open && !$openValid ? null : $this->minimum($amounts, $websiteId, $open, $minimum);
            if ($value === null) {
                throw new InvalidArgumentException('No valid gift card amount is available.');
            }
            return [$value, 'minimum'];
        }
        if (in_array($requested, $fixed, true)) {
            return [$requested, 'fixed'];
        }
        if ($openValid && $requested >= $lower && ($upper === null || $requested <= $upper)) {
            return [$requested, 'open'];
        }
        throw new InvalidArgumentException('Invalid gift card amount.');
    }

    /**
     * Read the default and website-specific fixed denominations.
     *
     * @param array $amounts
     * @param int $websiteId
     * @return float[]
     */
    private function values(array $amounts, int $websiteId): array
    {
        $values = [];
        foreach ($amounts as $row) {
            if (!is_array($row) || !isset($row['website_id'])
                || !in_array((int)$row['website_id'], [0, $websiteId], true)
            ) {
                continue;
            }
            $value = $this->positive($row['website_value'] ?? $row['value'] ?? null);
            if ($value !== null) {
                $values[] = $value;
            }
        }
        return $values;
    }

    /**
     * Convert a configured amount into a finite, positive number.
     *
     * @param mixed $value
     * @return float|null
     */
    private function positive(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float)$value) && (float)$value > 0 ? (float)$value : null;
    }
}
