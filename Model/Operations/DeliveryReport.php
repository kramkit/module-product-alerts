<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Operations;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

class DeliveryReport
{
    public const STATUSES = ['sending', 'sent', 'uncertain', 'reviewed', 'retry', 'failed'];
    private const PAGE_SIZE = 50;
    private const JOB = 'kramkit_product_alerts';

    /**
     * @param ResourceConnection $resource
     * @param DemandFilters $filterValidator
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DemandFilters $filterValidator
    ) {
    }

    /**
     * Collect delivery, attribution, and queue data for Admin.
     *
     * @param array $input Requested store scope, attempt dates, status, and page.
     */
    public function report(array $input): array
    {
        $scope = $this->filterValidator->fromInput(array_intersect_key($input, array_flip([
            'website_id', 'store_id', 'from', 'to', 'p',
        ])));
        $status = $input['delivery_status'] ?? '';
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid delivery status.');
        }
        $scope['delivery_status'] = $status;
        [$from, $to] = $this->filterValidator->dateBounds($scope);
        $db = $this->resource->getConnection();
        $ledger = $db->select()->from(['d' => $this->table()], []);
        $queue = $db->select()->from(['a' => $this->resource->getTableName('kramkit_product_alert')], []);
        if ($scope['website_id']) {
            $stores = $db->select()->from($this->resource->getTableName('store'), ['store_id'])
                ->where('website_id = ?', $scope['website_id']);
            $ledger->where('d.store_id IN ?', $stores);
            $queue->where('a.store_id IN ?', $stores);
        }
        if ($scope['store_id']) {
            $ledger->where('d.store_id = ?', $scope['store_id']);
            $queue->where('a.store_id = ?', $scope['store_id']);
        }
        if ($from !== null) {
            $ledger->where('d.created_at >= ?', $from);
        }
        if ($to !== null) {
            $ledger->where('d.created_at < ?', $to);
        }
        $counts = $db->fetchPairs((clone $ledger)->columns(['d.status', 'total' => 'COUNT(*)'])->group('d.status'));
        $currency = $db->fetchAll((clone $ledger)->columns([
            'd.currency',
            'clicks' => 'COUNT(d.clicked_at)',
            'orders' => 'COUNT(d.order_id)',
            'canceled' => "SUM(CASE WHEN d.order_id IS NOT NULL AND d.order_state = 'canceled' THEN 1 ELSE 0 END)",
            'refunded' => "SUM(CASE WHEN d.order_id IS NOT NULL AND d.order_state = 'refunded' THEN 1 ELSE 0 END)",
            'partial_refund' => 'SUM(CASE WHEN d.order_id IS NOT NULL'
                . " AND d.order_state = 'partial_refund' THEN 1 ELSE 0 END)",
            'net' => 'COALESCE(SUM(d.attributed_amount), 0)',
        ])->where('d.clicked_at IS NOT NULL OR d.order_id IS NOT NULL')
            ->group('d.currency')->order('d.currency ASC'));
        if ($status !== '') {
            $ledger->where('d.status = ?', $status);
        }
        $rows = $db->fetchAll($ledger->columns([
            'd.alert_id', 'd.store_id', 'd.product_id', 'd.status', 'd.attempts', 'd.created_at',
            'd.updated_at', 'd.reason', 'd.clicked_at', 'd.order_state',
        ])->order(['d.updated_at DESC', 'd.alert_id DESC'])
            ->limit(self::PAGE_SIZE + 1, ($scope['p'] - 1) * self::PAGE_SIZE));

        $now = gmdate('Y-m-d H:i:s');
        $waiting = $db->fetchRow($queue->columns([
            'due' => 'COUNT(*)', 'oldest_due' => 'MIN(a.check_at)',
        ])->where('a.status = ?', 'active')->where('a.check_at <= ?', $now)->where('a.expires_at > ?', $now));
        $schedule = $db->select()->from($this->resource->getTableName('cron_schedule'), [
            'status', 'scheduled_at', 'executed_at', 'finished_at',
        ])->where('job_code = ?', self::JOB);
        $latest = $db->fetchRow((clone $schedule)->where('scheduled_at <= ?', $now)
            ->order(['scheduled_at DESC', 'schedule_id DESC'])->limit(1));
        $success = $db->fetchOne($schedule->reset(Select::COLUMNS)
            ->columns(['finished_at'])->where('status = ?', 'success')->order('finished_at DESC')->limit(1));

        return [
            'filters' => $scope, 'counts' => $counts, 'attribution' => $currency,
            'rows' => array_slice($rows, 0, self::PAGE_SIZE), 'has_more' => count($rows) > self::PAGE_SIZE,
            'due' => (int)($waiting['due'] ?? 0), 'oldest_due' => $waiting['oldest_due'] ?? null,
            'cron' => $latest ?: [], 'last_success' => $success ?: null,
        ];
    }

    /**
     * Acknowledge an uncertain handoff while retaining its attempt history.
     *
     * @param int $alertId
     */
    public function review(int $alertId): bool
    {
        if ($alertId < 1) {
            return false;
        }
        return $this->resource->getConnection()->update(
            $this->table(),
            ['status' => 'reviewed', 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['alert_id = ?' => $alertId, 'status = ?' => 'uncertain']
        ) === 1;
    }

    /**
     * Resolve the ledger table name with the installation prefix.
     */
    private function table(): string
    {
        return $this->resource->getTableName('kramkit_product_alert_delivery');
    }
}
