<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use KramKit\ProductAlerts\Model\Config;
use KramKit\ProductAlerts\Model\Mailer;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Reminders
{
    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param Mailer $mailer
     * @param Review $review
     * @param StoreManagerInterface $stores
     * @param EncryptorInterface $encryptor
     * @param Emulation $emulation
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Mailer $mailer,
        private readonly Review $review,
        private readonly StoreManagerInterface $stores,
        private readonly EncryptorInterface $encryptor,
        private readonly Emulation $emulation,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Claim at most one opt-in reminder per expiry after checking the current offer.
     */
    public function execute(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_product_alert');
        $select = $db->select()->from($table)->where('remind = 1 AND reminded_at IS NULL')
            ->where('status = ?', 'active')->where('expires_at > ?', gmdate('Y-m-d H:i:s'))
            ->where('expires_at <= ?', gmdate('Y-m-d H:i:s', time() + 3 * 86400))->order('expires_at')->limit(100);
        foreach ($db->fetchAll($select) as $row) {
            $store = (int)$row['store_id'];
            $id = (int)$row['alert_id'];
            try {
                if (!$this->config->enabled($store, $row['kind']) || !$this->mailer->enabled($store)) {
                    continue;
                }
                $email = $this->encryptor->decrypt($row['recipient']);
                if (!$this->review->eligible($row, $email)) {
                    continue;
                }
                $this->emulation->startEnvironmentEmulation($store, Area::AREA_FRONTEND, true);
                try {
                    $offer = $this->review->resolve($row);
                    if ($offer->key !== $row['selection_key'] || ($row['kind'] !== 'stock' && $offer->price === null)) {
                        continue;
                    }
                    $url = $this->stores->getStore()->getUrl(
                        $row['customer_id'] ? 'productalerts/account/index' : 'productalerts/alert/index',
                        ['_nosid' => true, '_scope_to_url' => true, 'id' => $offer->productId]
                    );
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
                $transport = $this->mailer->prepare('reminder', $store, $email, [
                    'guest' => !$row['customer_id'], 'product_label' => $offer->label,
                    'expires' => $row['expires_at'], 'manage_url' => $url,
                ]);
                $now = gmdate('Y-m-d H:i:s');
                if ($db->update($table, ['reminded_at' => $now, 'revision' => new \Zend_Db_Expr('revision + 1')], [
                    'alert_id = ?' => $id, 'status = ?' => 'active', 'revision = ?' => $row['revision'],
                    'remind = 1 AND reminded_at IS NULL', 'expires_at > ?' => $now,
                ])) {
                    $this->mailer->send($transport, $store, hash('sha256', "remind|$id|" . $row['confirmed_at']));
                }
            } catch (\Throwable $e) {
                $this->logger->error('Unable to process an alert reminder.', ['id' => $id, 'type' => $e::class]);
            }
        }
    }
}
