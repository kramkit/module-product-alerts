<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Plugin;

use KramKit\ProductAlerts\Model\Delivery\Changes;

class Inventory
{
    /**
     * @param Changes $changes
     */
    public function __construct(private readonly Changes $changes)
    {
    }

    /**
     * Signal affected SKUs after source saves or reservation appends.
     *
     * @param object $subject
     * @param mixed $result
     * @param array $items
     */
    public function afterExecute(object $subject, mixed $result, array $items): mixed
    {
        $this->changes->signal(array_map(static fn($item) => $item->getSku(), $items));
        return $result;
    }
}
