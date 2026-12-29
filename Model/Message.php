<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use Magento\Store\Model\StoreManagerInterface;

class Message
{
    /**
     * @param StoreManagerInterface $stores
     */
    public function __construct(private readonly StoreManagerInterface $stores)
    {
    }

    /**
     * Create a management link for the originating store without a session ID.
     *
     * @param string $action
     * @param string $token
     */
    public function url(string $action, string $token): string
    {
        return $this->stores->getStore()->getUrl('productalerts/alert/manage', [
            '_nosid' => true, '_scope_to_url' => true, '_query' => ['action' => $action, 'token' => $token],
        ]);
    }

    /**
     * Describe the stored trigger and its price basis in the current locale.
     *
     * @param array $alert
     */
    public function condition(array $alert): string
    {
        $number = static fn(string $value): string => rtrim(rtrim($value, '0'), '.') ?: '0';
        $baseline = $alert['currency'] . ' ' . $number($alert['baseline']);
        return (string)match ($alert['kind']) {
            'stock' => __('When this selection is back in stock'),
            'drop' => __('When the price falls below %1', $baseline),
            'target' => __('When the price is %1 or less', $alert['currency'] . ' ' . $number($alert['threshold'])),
            'percent' => __('When the price drops by at least %1% from %2', $number($alert['threshold']), $baseline),
        };
    }
}
