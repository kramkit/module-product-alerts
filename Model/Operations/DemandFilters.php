<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Operations;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class DemandFilters
{
    public const STATUSES = ['pending', 'active', 'paused', 'sending', 'sent', 'uncertain', 'failed'];
    public const KINDS = ['stock', 'drop', 'target', 'percent'];
    public const REASONS = [
        'unchecked', 'unavailable', 'unchanged', 'above_target', 'disabled', 'account_changed',
        'offer_changed', 'selection_unavailable', 'evaluation_error', 'stock_budget', 'recipient_limit',
        'delivery_retry', 'delivery_failed', 'restricted', 'native_enabled',
    ];

    /**
     * Normalize and validate the demand report filters.
     *
     * @param array $input
     */
    public function fromInput(array $input): array
    {
        $filters = [
            'website_id' => $this->integer($input, 'website_id', 65535),
            'store_id' => $this->integer($input, 'store_id', 65535),
            'product_id' => $this->integer($input, 'product_id', 4294967295, 1),
            'sku' => $this->sku($input, 'sku'),
            'variant_sku' => $this->sku($input, 'variant_sku'),
            'kind' => $this->choice($input, 'kind', self::KINDS),
            'status' => $this->choice($input, 'status', self::STATUSES) ?? 'active',
            'reason' => $this->choice($input, 'reason', self::REASONS),
            'from' => $this->date($input, 'from'),
            'to' => $this->date($input, 'to'),
            'age_min' => $this->integer($input, 'age_min', 36500),
            'age_max' => $this->integer($input, 'age_max', 36500),
            'p' => max(1, $this->integer($input, 'p', 10000) ?? 1),
        ];
        $this->ordered($filters['from'], $filters['to']);
        $this->ordered($filters['age_min'], $filters['age_max']);
        return $filters;
    }

    /**
     * Convert inclusive UTC dates to a half-open time range.
     *
     * @param array $input
     */
    public function dateBounds(array $input): array
    {
        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');
        $this->ordered($from, $to);
        return [
            $from === null ? null : $from . ' 00:00:00',
            $to === null ? null : (new DateTimeImmutable($to, new DateTimeZone('UTC')))
                ->modify('+1 day')->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Validate the order of optional range endpoints.
     *
     * @param string|int|null $from
     * @param string|int|null $to
     */
    private function ordered(string|int|null $from, string|int|null $to): void
    {
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('The start of a range must come before its end.');
        }
    }

    /**
     * Read a single nonempty filter value.
     *
     * @param array $input
     * @param string $key
     */
    private function value(array $input, string $key): ?string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('Filter values must contain one value.');
        }
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }

    /**
     * Validate an optional whole number within the supported range.
     *
     * @param array $input
     * @param string $key
     * @param int $max
     * @param int $min
     */
    private function integer(array $input, string $key, int $max, int $min = 0): ?int
    {
        $value = $this->value($input, $key);
        if ($value === null) {
            return null;
        }
        if (!preg_match('/^[0-9]{1,10}$/D', $value) || (int)$value < $min || (int)$value > $max) {
            throw new InvalidArgumentException('A numeric filter is out of range.');
        }
        return (int)$value;
    }

    /**
     * Validate an optional exact SKU.
     *
     * @param array $input
     * @param string $key
     */
    private function sku(array $input, string $key): ?string
    {
        $sku = $this->value($input, $key);
        if ($sku !== null && (mb_strlen($sku) > 64 || preg_match('/[\x00-\x1F\x7F]/', $sku))) {
            throw new InvalidArgumentException('Enter a valid SKU of up to 64 characters.');
        }
        return $sku;
    }

    /**
     * Validate an optional value against the supported choices.
     *
     * @param array $input
     * @param string $key
     * @param array $choices
     */
    private function choice(array $input, string $key, array $choices): ?string
    {
        $value = $this->value($input, $key);
        if ($value !== null && !in_array($value, $choices, true)) {
            throw new InvalidArgumentException('An option filter is invalid.');
        }
        return $value;
    }

    /**
     * Validate an optional UTC calendar date.
     *
     * @param array $input
     * @param string $key
     */
    private function date(array $input, string $key): ?string
    {
        $value = $this->value($input, $key);
        if ($value === null) {
            return null;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $date)
            || (int)$date[1] < 1000 || (int)$date[1] >= 9999
            || !checkdate((int)$date[2], (int)$date[3], (int)$date[1])
        ) {
            throw new InvalidArgumentException('Enter valid UTC dates in YYYY-MM-DD format.');
        }
        return $value;
    }
}
