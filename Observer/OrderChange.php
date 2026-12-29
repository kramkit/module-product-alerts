<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Observer;

use KramKit\ProductAlerts\Model\Config;
use KramKit\ProductAlerts\Model\Tracking\OrderMatch;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class OrderChange implements ObserverInterface
{
    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param OrderMatch $match
     * @param EncryptorInterface $encryptor
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly OrderMatch $match,
        private readonly EncryptorInterface $encryptor,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Keep optional attribution failures isolated from order processing.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof Order || !$order->getId()) {
            return;
        }
        try {
            $this->update($order);
        } catch (\Throwable $e) {
            $this->logger->warning('Order attribution unavailable.', ['type' => $e::class]);
        }
    }

    /**
     * Attribute at most one matching delivery and refresh its net amount after changes.
     *
     * @param Order $order
     */
    private function update(Order $order): void
    {
        $store = (int)$order->getStoreId();
        if (!$this->config->flag('tracking', $store) || !$order->getCreatedAt() || !$order->getCustomerEmail()) {
            return;
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_product_alert_delivery');
        $orderId = (int)$order->getId();
        $existing = $db->fetchRow($db->select()->from($table)->where('order_id = ?', $orderId));
        $key = $this->encryptor->hash('alert-order|' . strtolower(trim((string)$order->getCustomerEmail())));
        $candidates = $existing ? [$existing] : $db->fetchAll(
            $db->select()->from($table)->where('store_id = ?', $store)
                ->where('recipient_key = ?', $key)->where('currency = ?', $order->getBaseCurrencyCode())
                ->where('order_id IS NULL')->where('status = ?', 'sent')
                ->where('clicked_at <= ?', $order->getCreatedAt())
                ->where('clicked_at >= ?', gmdate('Y-m-d H:i:s', strtotime($order->getCreatedAt() . ' UTC') - 604800))
                ->order(['clicked_at DESC', 'alert_id DESC'])->limit(100)
        );
        foreach ($candidates as $row) {
            $amount = $this->match->amount($order, $row);
            if ($amount === null) {
                continue;
            }
            $state = $order->getState();
            if ($state !== Order::STATE_CANCELED && (float)$order->getBaseTotalRefunded() > 0) {
                $state = $amount > 0 ? 'partial_refund' : 'refunded';
            }
            $db->update($table, [
                'order_id' => $orderId, 'attributed_at' => $order->getCreatedAt(), 'order_state' => $state,
                'attributed_amount' => $amount, 'click_hash' => null, 'recipient_key' => null,
            ], ['alert_id = ?' => $row['alert_id'], '(order_id IS NULL OR order_id = ?)' => $orderId]);
            return;
        }
    }
}
