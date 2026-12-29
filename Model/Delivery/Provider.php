<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use Magento\Framework\Mail\TransportInterface;

/** Override in DI for a transport supporting a provider-side idempotency key. */
class Provider
{
    /**
     * Hand the prepared email to Magento or an idempotent provider adapter.
     *
     * @param TransportInterface $transport
     * @param string $intent
     */
    public function deliver(TransportInterface $transport, string $intent): void
    {
        $transport->sendMessage();
    }
}
