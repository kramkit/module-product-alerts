<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;

/** Client input and the persisted representation share the same schema. */
class Selection
{
    /**
     * @var list<int> Validated child, selection or download IDs.
     */
    public readonly array $picks;

    /**
     * @var float|null Requested quantity of the parent offer.
     */
    public readonly ?float $quantity;

    /**
     * @var array Requested quantities keyed by child or bundle selection ID.
     */
    public readonly array $quantities;

    /**
     * @var array Values keyed by customizable option ID.
     */
    public readonly array $options;

    /**
     * @var float|null Explicit gift card denomination.
     */
    public readonly ?float $giftCardAmount;

    /**
     * @var bool Whether the input uses the original flat ID list.
     */
    public readonly bool $legacy;

    /**
     * Decode a stored selection or validate the supported shopper input fields.
     *
     * @param array $input
     * @param Choices $choices
     * @throws InvalidArgumentException
     */
    public function __construct(array $input, Choices $choices)
    {
        $this->legacy = array_is_list($input);
        if ($this->legacy) {
            $this->picks = $choices->ids($input);
            $this->quantity = null;
            $this->quantities = [];
            $this->options = [];
            $this->giftCardAmount = null;
            return;
        }
        if (array_diff_key($input, array_flip(['pick', 'qty', 'quantities', 'options', 'giftcard_amount']))) {
            throw new InvalidArgumentException('Unknown product selection field.');
        }
        $picks = $input['pick'] ?? [];
        if (!is_array($picks) || !array_is_list($picks)) {
            throw new InvalidArgumentException('Invalid product choices.');
        }
        $this->picks = $choices->ids($picks);
        $this->quantity = $this->decimal($input['qty'] ?? null);
        $this->quantities = $this->map($input['quantities'] ?? []);
        $this->options = $this->map($input['options'] ?? []);
        $this->giftCardAmount = $this->decimal($input['giftcard_amount'] ?? null);
    }

    /**
     * Read the requested quantity of a selected child or bundle component.
     *
     * @param int $id
     * @return float|null
     * @throws InvalidArgumentException
     */
    public function componentQuantity(int $id): ?float
    {
        return $this->decimal($this->quantities[$id] ?? null);
    }

    /**
     * Parse quantities or amounts with up to four decimal places.
     *
     * @param mixed $value
     * @return float|null
     * @throws InvalidArgumentException
     */
    private function decimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,4})?$/D', (string)$value)
            || (float)$value <= 0
        ) {
            throw new InvalidArgumentException('Enter a positive number with up to four decimal places.');
        }
        return (float)$value;
    }

    /**
     * Validate the keys in a selection map and omit blank form values.
     *
     * @param mixed $input
     * @return array
     * @throws InvalidArgumentException
     */
    private function map(mixed $input): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException('Invalid product selection.');
        }
        $values = [];
        foreach ($input as $key => $value) {
            if (!is_int($key) || $key <= 0 || $key > 4294967295) {
                throw new InvalidArgumentException('Invalid product selection ID.');
            }
            if ($value !== '' && $value !== []) {
                $values[$key] = $value;
            }
        }
        ksort($values, SORT_NUMERIC);
        return $values;
    }
}
