<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Storefront;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Choices;

/** Translate public product page fields and private chooser submissions to catalog selections. */
class SelectionInput
{
    private const ENUMERATED = ['drop_down', 'radio', 'checkbox', 'multiple'];
    private const MAX_SELECTION_BYTES = 32000;

    /**
     * @param Choices $choices
     */
    public function __construct(private readonly Choices $choices)
    {
    }

    /**
     * Read one positive Magento product identifier.
     *
     * @param mixed $id
     */
    public function productId(mixed $id): int
    {
        return $this->choices->ids([$id])[0] ?? 0;
    }

    /**
     * Accept public catalog IDs and quantities without accepting personalized text from URLs.
     *
     * @param string $type
     * @param array $query
     * @param array $groups
     * @param array $options
     * @param callable|null $variant
     */
    public function fromProductPage(
        string $type,
        array $query,
        array $groups,
        array $options,
        ?callable $variant = null
    ): array {
        $selection = ['pick' => []];
        if (array_key_exists('pick', $query)) {
            $selection['pick'] = $this->idList($query['pick']);
        } else {
            switch ($type) {
                case 'configurable':
                    $values = $this->map($query['super_attribute'] ?? []);
                    foreach ($values as $attributeId => $value) {
                        $values[$attributeId] = $this->idList([$value])[0] ?? 0;
                    }
                    $id = $values && !in_array(0, $values, true) && $variant ? $variant($values) : 0;
                    $selection['pick'] = $id ? [$id] : [];
                    break;
                case 'grouped':
                    [$selection['pick'], $selection['quantities']] = $this->grouped($query['super_group'] ?? []);
                    break;
                case 'bundle':
                    [$selection['pick'], $selection['quantities']] = $this->bundle($groups, $query);
                    break;
                case 'downloadable':
                    if ($groups) {
                        $selection['pick'] = $this->idList($query['links'] ?? []);
                    }
                    break;
            }
        }
        if ($type !== 'grouped' && isset($query['qty'])) {
            $selection['qty'] = $query['qty'];
        }
        $selectedOptions = $this->map($query['options'] ?? []);
        foreach (array_intersect_key($selectedOptions, $options) as $id => $value) {
            $option = $options[$id];
            if (!in_array($option['type'], self::ENUMERATED, true) || $this->emptyChoice($value)) {
                continue;
            }
            if (!$option['multiple'] && is_array($value)) {
                throw new InvalidArgumentException('Choose one customizable option value.');
            }
            $ids = $this->idList(array_values((array)$value));
            if (array_diff($ids, array_keys($option['items']))) {
                throw new InvalidArgumentException('Check the selected options.');
            }
            if ($ids) {
                $selection['options'][$id] = $option['multiple'] ? $ids : $ids[0];
            }
        }
        return $selection;
    }

    /**
     * Read a new chooser submission or an earlier review being edited.
     *
     * @param string $type
     * @param array $post
     */
    public function fromChooser(string $type, #[\SensitiveParameter] array $post): array
    {
        if (($post['edit'] ?? null) === '1') {
            return $this->decode($post['selection'] ?? null);
        }

        $selection = ['pick' => $this->idList($post['pick'] ?? [])];
        $quantities = $this->map($post['quantities'] ?? []);
        if ($type === 'grouped') {
            [$selection['pick'], $selection['quantities']] = $this->grouped($quantities);
        } elseif ($type === 'bundle') {
            $selection['quantities'] = array_intersect_key($quantities, array_fill_keys($selection['pick'], true));
        }
        if ($type !== 'grouped' && isset($post['qty'])) {
            $selection['qty'] = $post['qty'];
        }
        if (isset($post['options'])) {
            $selection['options'] = $this->map($post['options']);
        }
        if ($type === 'giftcard') {
            $choice = $post['giftcard_choice'] ?? '';
            $selection['giftcard_amount'] = $choice === 'open' ? ($post['giftcard_amount'] ?? '') : $choice;
            if ($choice === 'open' && $selection['giftcard_amount'] === '') {
                throw new InvalidArgumentException('Enter an amount for your gift card.');
            }
        }
        return $selection;
    }

    /**
     * Read a bounded selection posted by the review form.
     *
     * @param mixed $raw
     */
    public function decode(#[\SensitiveParameter] mixed $raw): array
    {
        $selection = is_string($raw) && strlen($raw) <= self::MAX_SELECTION_BYTES ? json_decode($raw, true, 8) : null;
        if (!is_array($selection)) {
            throw new InvalidArgumentException('Invalid product selection.');
        }
        return $selection;
    }

    /**
     * Serialize the canonical selection for the private review form.
     *
     * @param array $selection
     */
    public function encode(#[\SensitiveParameter] array $selection): string
    {
        $json = json_encode($selection, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_SELECTION_BYTES) {
            throw new InvalidArgumentException('Selection is too large.');
        }
        return $json;
    }

    /**
     * Omit unselected lines and retain each positive quantity.
     *
     * @param mixed $values
     */
    private function grouped(mixed $values): array
    {
        $quantities = [];
        foreach ($this->map($values) as $id => $value) {
            if (!$this->emptyChoice($value) && !(is_string($value) && preg_match('/\A0+(?:\.0{1,4})?\z/', $value))) {
                $quantities[$id] = $value;
            }
        }
        return [array_keys($quantities), $quantities];
    }

    /**
     * Normalize Magento bundle field names and user-defined component amounts.
     *
     * @param array $groups
     * @param array $query
     */
    private function bundle(array $groups, array $query): array
    {
        $picks = [];
        $quantities = [];
        $requested = $this->map($query['bundle_option'] ?? []);
        $amounts = $this->map($query['bundle_option_qty'] ?? []);
        foreach ($requested as $groupId => $value) {
            if ($this->emptyChoice($value)) {
                continue;
            }
            $group = $groups[$groupId] ?? null;
            $ids = $this->idList(array_values((array)$value));
            if (!$group || array_diff($ids, array_keys($group['items'])) || (!$group['multiple'] && count($ids) > 1)) {
                throw new InvalidArgumentException('Check the selected options.');
            }
            $amount = $amounts[$groupId] ?? '';
            if (is_array($amount)) {
                $quantities += array_intersect_key($this->map($amount), array_fill_keys($ids, true));
            } elseif ($amount !== '' && count($ids) === 1) {
                $quantities[$ids[0]] = $amount;
            } elseif ($amount !== '' && array_intersect_key(
                array_filter($group['quantities'] ?? [], static fn (array $item): bool => $item['changeable']),
                array_fill_keys($ids, true)
            )) {
                throw new InvalidArgumentException('Enter the quantity for each bundle choice.');
            }
            array_push($picks, ...$ids);
        }
        return [$picks, $quantities];
    }

    /**
     * Check selected IDs and omit empty optional controls.
     *
     * @param mixed $values
     */
    private function idList(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('Invalid product choices.');
        }
        return $this->choices->ids($values);
    }

    /**
     * Require a map with positive Magento identifiers as keys.
     *
     * @param mixed $values
     */
    private function map(mixed $values): array
    {
        if (!is_array($values)) {
            throw new InvalidArgumentException('Invalid product selection.');
        }
        $this->choices->ids(array_keys($values));
        return $values;
    }

    /**
     * Recognize a blank optional control without discarding malformed input.
     *
     * @param mixed $value
     */
    private function emptyChoice(mixed $value): bool
    {
        return in_array($value, ['', '0', 0, []], true);
    }
}
