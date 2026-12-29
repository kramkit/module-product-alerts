<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Delivery;

use KramKit\ProductAlerts\Model\Alerts;
use Magento\Framework\App\ResourceConnection;

class Ledger
{
    /**
     * @param ResourceConnection $resource
     * @param Budget $budget
     * @param Alerts $alerts
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Budget $budget,
        private readonly Alerts $alerts
    ) {
    }

    /**
     * Keep one provider identifier across preparation retries of this request.
     *
     * @param array $row
     */
    public function intent(array $row): string
    {
        return hash('sha256', 'product-alert|' . $row['alert_id'] . '|' . $row['request_key']);
    }

    /**
     * A sending record is durable before the provider can see this message.
     *
     * @param array $row
     * @param array $limits
     * @param array $tracking
     */
    public function acquire(array $row, array $limits, array $tracking): string
    {
        $db = $this->resource->getConnection();
        $id = (int)$row['alert_id'];
        $revision = (int)$row['revision'];
        $db->beginTransaction();
        try {
            if (!$this->alerts->claim($id, $revision)) {
                $db->rollBack();
                return 'stale';
            }
            $reason = $this->budget->consume($limits);
            if (!$reason) {
                $this->record($row, 'sending', null, $tracking);
                $db->commit();
                return 'acquired';
            }
            $db->rollBack();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $reason;
    }

    /**
     * Retry only work known to have failed before any transport handoff.
     *
     * @param array $row
     */
    public function preparationFailed(array $row): void
    {
        $db = $this->resource->getConnection();
        $attempt = (int)$row['attempts'] + 1;
        $failed = $attempt >= 4;
        $reason = $failed ? 'delivery_failed' : 'delivery_retry';
        $fields = [
            'reason' => $reason, 'attempts' => $attempt, 'last_checked_at' => gmdate('Y-m-d H:i:s'),
            'check_at' => gmdate('Y-m-d H:i:s', time() + 300 * (2 ** ($attempt - 1))),
        ];
        if ($failed) {
            $fields = $this->alerts->terminal('failed') + ['attempts' => $attempt];
            $fields['reason'] = $reason;
        }
        $db->beginTransaction();
        try {
            $updated = $db->update($this->resource->getTableName('kramkit_product_alert'), $fields, [
                'alert_id = ?' => $row['alert_id'], 'revision = ?' => $row['revision'],
                'status = ?' => 'active', 'check_at <= ?' => gmdate('Y-m-d H:i:s'),
            ]);
            if ($updated) {
                $this->record($row, $failed ? 'failed' : 'retry', $reason, []);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Update the ledger entry without resetting the first attempt timestamp.
     *
     * @param array $row
     * @param string $status
     * @param string|null $reason
     * @param array $tracking
     */
    private function record(array $row, string $status, ?string $reason, array $tracking): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $data = [
            'alert_id' => $row['alert_id'], 'store_id' => $row['store_id'], 'product_id' => $row['product_id'],
            'currency' => $row['currency'], 'status' => $status, 'reason' => $reason, 'intent' => $this->intent($row),
            'attempts' => (int)$row['attempts'] + 1, 'created_at' => $now, 'updated_at' => $now,
            'match_request' => $tracking['match_request'] ?? null,
            'click_hash' => $tracking['click_hash'] ?? null, 'recipient_key' => $tracking['recipient_key'] ?? null,
        ];
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_product_alert_delivery'),
            $data,
            array_diff(array_keys($data), ['alert_id', 'created_at'])
        );
    }
}
