<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;

class Choices
{
    /**
     * Return sorted IDs after checking required groups, cardinality and ownership.
     *
     * @param array $groups
     * @param array $values
     * @return list<int>
     */
    public function validate(array $groups, array $values): array
    {
        $selected = array_fill_keys($this->ids($values), true);
        $unmatched = $selected;
        foreach ($groups as $group) {
            $found = array_intersect_key($group['items'], $selected);
            if (($group['required'] && !$found) || (!$group['multiple'] && count($found) > 1)) {
                throw new InvalidArgumentException('Check the selected options.');
            }
            $unmatched = array_diff_key($unmatched, $found);
        }
        if ($unmatched || ($groups && !$selected)) {
            throw new InvalidArgumentException('Select a valid product option.');
        }
        return array_keys($selected);
    }

    /**
     * Parse a canonical list of distinct, positive Magento entity IDs.
     *
     * @param array $values
     * @return list<int>
     * @throws InvalidArgumentException
     */
    public function ids(array $values): array
    {
        $selected = [];
        foreach ($values as $value) {
            if ($value === '') {
                continue;
            }
            if ((!is_int($value) && !is_string($value))
                || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
                || (int)$value > 4294967295
                || isset($selected[(int)$value])
            ) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $selected[(int)$value] = true;
        }
        ksort($selected, SORT_NUMERIC);
        return array_keys($selected);
    }
}
