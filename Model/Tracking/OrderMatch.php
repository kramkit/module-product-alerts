<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Tracking;

use Magento\Sales\Model\Order;

class OrderMatch
{
    /**
     * Credit only the matching selection's merchandise subtotal in the website base currency.
     *
     * @param Order $order
     * @param array $delivery
     */
    public function amount(Order $order, array $delivery): ?float
    {
        $match = json_decode((string)$delivery['match_request'], true, 16, JSON_THROW_ON_ERROR);
        $group = $match['super_group'] ?? [];
        $credited = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $product = (int)$item->getProductId();
            $input = (array)$item->getProductOptionByCode('info_buyRequest');
            if ($group) {
                if (!isset($group[$product]) || (float)$item->getQtyOrdered() < $group[$product]
                    || (int)($input['product'] ?? 0) !== (int)$delivery['product_id']
                ) {
                    continue;
                }
                unset($group[$product]);
            } else {
                if (isset($match['super_group']) || $product !== (int)$delivery['product_id']
                    || (float)$item->getQtyOrdered() < ($match['qty'] ?? 1)
                    || !$this->matches($match, $input)
                ) {
                    continue;
                }
            }
            $lines = $item->isChildrenCalculated() ? $item->getChildrenItems() : [$item];
            foreach ($lines as $line) {
                $credited[] = max(0.0, (float)$line->getBaseRowTotal() - (float)$line->getBaseDiscountAmount()
                    - (float)$line->getBaseAmountRefunded() + (float)$line->getBaseDiscountRefunded()
                    - (float)$line->getBasePrice() * (float)$line->getQtyCanceled());
            }
            if (!$group) {
                break;
            }
        }
        if (!$credited || $group) {
            return null;
        }
        return $order->getState() === Order::STATE_CANCELED ? 0.0 : array_sum($credited);
    }

    /**
     * Compare order purchase options with the recorded public selection.
     *
     * @param array $match
     * @param array $input
     */
    private function matches(array $match, array $input): bool
    {
        if (!empty($input['options'])) {
            return false;
        }
        foreach (['super_attribute', 'bundle_option', 'bundle_option_qty', 'links'] as $key) {
            $expected = $match[$key] ?? [];
            $actual = $input[$key] ?? [];
            if (!is_array($actual) || $this->normalize($expected) !== $this->normalize($actual)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compare numeric identifiers independently of posted type and list order.
     *
     * @param array $values
     */
    private function normalize(array $values): array
    {
        $out = [];
        foreach ($values as $id => $value) {
            if (!is_array($value) && !is_numeric($value)) {
                continue;
            }
            $out[$id] = is_array($value) ? $this->normalize($value) : (float)$value;
        }
        if (array_is_list($out)) {
            sort($out);
        } else {
            ksort($out);
        }
        return $out;
    }
}
