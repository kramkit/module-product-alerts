<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

use InvalidArgumentException;
use Magento\Catalog\Model\Product;

class PurchaseOptions
{
    private const SINGLE = ['drop_down', 'radio'];
    private const MULTIPLE = ['checkbox', 'multiple'];
    private const TEXT = ['field', 'area'];
    private const DATE = ['date', 'date_time', 'time'];
    private const MAX_LENGTH = 1000;

    /**
     * Provide the validator used for enumerated option values.
     *
     * @param Choices $choices
     */
    public function __construct(private readonly Choices $choices)
    {
    }

    /**
     * Describe customizable options and their allowed values for the alert form.
     *
     * @param Product $product
     * @return array
     */
    public function describe(Product $product): array
    {
        $result = [];
        foreach ((array)$product->getOptions() as $option) {
            $type = (string)$option->getType();
            $items = [];
            foreach ((array)$option->getValues() as $value) {
                $items[(int)$value->getOptionTypeId()] = (string)$value->getTitle();
            }
            $length = (int)$option->getMaxCharacters();
            $result[(int)$option->getId()] = [
                'label' => (string)$option->getTitle(),
                'type' => $type,
                'required' => (bool)$option->getIsRequire(),
                'multiple' => in_array($type, self::MULTIPLE, true),
                'items' => $items,
                'max_length' => $length > 0 ? min($length, self::MAX_LENGTH) : self::MAX_LENGTH,
            ];
        }
        return $result;
    }

    /**
     * Add validated Magento quote option values for native final price calculation.
     *
     * @param Product $product
     * @param array $input Values keyed by customizable option ID.
     * @return array Canonical selection, labels, safe buy request values and option identity.
     * @throws InvalidArgumentException
     */
    public function apply(Product $product, array $input): array
    {
        $definitions = $this->describe($product);
        if (array_diff_key($input, $definitions)) {
            throw new InvalidArgumentException('Unknown customizable option.');
        }
        $selection = [];
        $labels = [];
        $buyRequest = [];
        $identity = [];
        foreach ($definitions as $id => $option) {
            $value = $input[$id] ?? null;
            if ($value === null || $value === '') {
                if ($option['required']) {
                    throw new InvalidArgumentException('Choose a value for each required customizable option.');
                }
                continue;
            }
            $type = $option['type'];
            $label = $option['label'];
            if (in_array($type, self::SINGLE, true) || $option['multiple']) {
                if (!$option['multiple'] && is_array($value)) {
                    throw new InvalidArgumentException('Choose one customizable option value.');
                }
                $ids = $this->choices->validate([$option + ['required' => false]], (array)$value);
                $value = $option['multiple'] ? $ids : $ids[0];
                $prepared = implode(',', $ids);
                $label .= ' · ' . implode(' / ', array_intersect_key($option['items'], array_flip($ids)));
                $buyRequest[$id] = $value;
            } elseif (in_array($type, self::TEXT, true)) {
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
                    || trim($value) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
                    || ($type === 'field' && preg_match('/[\r\n\t]/', $value))
                ) {
                    throw new InvalidArgumentException('Invalid customizable text option.');
                }
                $value = str_replace(["\r\n", "\n\r", "\r"], "\n", trim($value));
                if (mb_strlen($value, 'UTF-8') > $option['max_length']) {
                    throw new InvalidArgumentException('Customizable text option is too long.');
                }
                $prepared = $value;
            } elseif (in_array($type, self::DATE, true)) {
                $prepared = $this->date($type, $value);
            } else {
                throw new InvalidArgumentException('This customizable option is unavailable for alerts.');
            }
            $product->addCustomOption('option_' . $id, $prepared);
            $selection[$id] = $value;
            $identity[$id] = [$type, $value];
            $labels[] = $label;
        }
        if ($selection) {
            $product->addCustomOption('option_ids', implode(',', array_keys($selection)));
        }
        ksort($selection);
        ksort($identity);
        return [$selection, $labels, $buyRequest, $identity];
    }

    /**
     * Validate a date or time field and convert it to Magento quote option format.
     *
     * @param string $type
     * @param mixed $value
     * @return string
     * @throws InvalidArgumentException
     */
    private function date(string $type, mixed $value): string
    {
        $pattern = match ($type) {
            'date' => '/^(?<year>[0-9]{4})-(?<month>[0-9]{2})-(?<day>[0-9]{2})$/D',
            'date_time' =>
                '/^(?<year>[0-9]{4})-(?<month>[0-9]{2})-(?<day>[0-9]{2})T(?<hour>[0-9]{2}):(?<minute>[0-9]{2})$/D',
            'time' => '/^(?<hour>[0-9]{2}):(?<minute>[0-9]{2})$/D',
        };
        if (!is_string($value) || !preg_match($pattern, $value, $parts)
            || (isset($parts['year']) && !checkdate((int)$parts['month'], (int)$parts['day'], (int)$parts['year']))
            || (int)($parts['hour'] ?? 0) > 23 || (int)($parts['minute'] ?? 0) > 59
        ) {
            throw new InvalidArgumentException('Invalid customizable date or time option.');
        }
        return match ($type) {
            'date' => $value . ' 00:00:00',
            'date_time' => str_replace('T', ' ', $value) . ':00',
            'time' => $value . ':00',
        };
    }
}
