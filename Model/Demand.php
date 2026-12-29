<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use KramKit\ProductAlerts\Model\Operations\DemandFilters;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Zend_Db_Expr;

class Demand
{
    public const PAGE_SIZE = 50;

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
     * Report retained requests without destinations, tokens, account IDs or prices.
     *
     * @param int $storeId Default store scope, or zero for all stores.
     * @param array $input Report filters and page number.
     */
    public function report(int $storeId = 0, array $input = []): array
    {
        $filters = $this->filterValidator->fromInput($input + ['store_id' => $storeId]);
        $db = $this->resource->getConnection();
        $now = time();
        $query = $db->select()->from(
            ['a' => $this->resource->getTableName('kramkit_product_alert')],
            []
        )->where('a.expires_at > ?', gmdate('Y-m-d H:i:s', $now));
        $this->applyFilters($query, $filters, $now);

        $totals = $db->fetchPairs((clone $query)->columns(['a.status', 'total' => 'COUNT(*)'])->group('a.status'));
        $rows = $db->fetchAll($query->columns([
            'a.store_id', 'a.product_id', 'a.kind', 'a.reason',
            'selection' => 'MAX(a.selection)', 'sample_id' => 'MIN(a.alert_id)',
            'requests' => 'COUNT(*)', 'oldest' => 'MIN(a.confirmed_at)',
            'last_checked' => 'MAX(a.last_checked_at)', 'next_check' => 'MIN(a.check_at)',
        ])->where('a.status = ?', $filters['status'])
            ->group(['a.store_id', 'a.product_id', 'a.kind', 'a.selection_key', 'a.reason'])
            ->order(['requests DESC', 'oldest ASC', 'a.product_id ASC', 'sample_id ASC'])
            ->limit(self::PAGE_SIZE + 1, ($filters['p'] - 1) * self::PAGE_SIZE));
        return [
            'totals' => $totals,
            'rows' => $this->describe(array_slice($rows, 0, self::PAGE_SIZE)),
            'has_more' => count($rows) > self::PAGE_SIZE,
            'filters' => $filters,
        ];
    }

    /**
     * Apply the filters shared by the group and totals queries.
     *
     * @param Select $query
     * @param array $filters
     * @param int $now Unix timestamp used for age filters.
     */
    private function applyFilters(Select $query, array $filters, int $now): void
    {
        $db = $this->resource->getConnection();
        if ($filters['website_id']) {
            $query->where('a.store_id IN ?', $db->select()
                ->from($this->resource->getTableName('store'), ['store_id'])
                ->where('website_id = ?', $filters['website_id']));
        }
        foreach (['store_id', 'product_id', 'kind'] as $field) {
            if ($filters[$field]) {
                $query->where('a.' . $field . ' = ?', $filters[$field]);
            }
        }
        if ($filters['reason'] === 'unchecked') {
            $query->where('a.reason IS NULL')->where('a.last_checked_at IS NULL');
        } elseif ($filters['reason'] !== null) {
            $query->where('a.reason = ?', $filters['reason']);
        }
        [$from, $to] = $this->filterValidator->dateBounds($filters);
        if ($from !== null) {
            $query->where('a.created_at >= ?', $from);
        }
        if ($to !== null) {
            $query->where('a.created_at < ?', $to);
        }
        if ($filters['age_min'] !== null) {
            $query->where('a.confirmed_at <= ?', gmdate('Y-m-d H:i:s', $now - $filters['age_min'] * 86400));
        }
        if ($filters['age_max'] !== null) {
            $query->where('a.confirmed_at > ?', gmdate('Y-m-d H:i:s', $now - ($filters['age_max'] + 1) * 86400));
        }
        $products = $this->resource->getTableName('catalog_product_entity');
        if ($filters['sku'] !== null) {
            $query->where('a.product_id IN ?', $db->select()->from($products, ['entity_id'])
                ->where('sku = ?', $filters['sku']));
        }
        if ($filters['variant_sku'] !== null) {
            $this->applySelectionSku($query, $filters['variant_sku']);
        }
    }

    /**
     * Match the selection index or a legacy configurable or grouped child.
     *
     * @param Select $query
     * @param string $sku
     */
    private function applySelectionSku(Select $query, string $sku): void
    {
        $db = $this->resource->getConnection();
        $index = $this->resource->getTableName('kramkit_product_alert_sku');
        $products = $this->resource->getTableName('catalog_product_entity');
        $indexed = $db->select()->from(['i' => $index], ['alert_id'])->where('i.sku = ?', $sku);
        $hasIndex = $db->select()->from(['i' => $index], ['i.alert_id'])->where('i.alert_id = a.alert_id');

        // The original alpha stored child IDs for configurable and grouped requests.
        $selection = "JSON_EXTRACT(IF(JSON_VALID(a.selection), a.selection, '[]'), '$[0]')";
        $legacy = $db->select()->from(['c' => $products], ['c.entity_id'])
            ->joinInner(
                ['p' => $products],
                "p.entity_id = a.product_id AND p.type_id IN ('configurable', 'grouped')",
                []
            )
            ->where('c.sku = ?', $sku)->where('c.entity_id = ' . $selection);
        $query->where('?', new Zend_Db_Expr(
            'a.alert_id IN (' . $indexed . ') OR (NOT EXISTS (' . $hasIndex . ') AND EXISTS (' . $legacy . '))'
        ));
    }

    /**
     * Add catalog details and keep private selection data out of the result.
     *
     * @param array $rows
     */
    private function describe(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $db = $this->resource->getConnection();
        $products = $this->resource->getTableName('catalog_product_entity');
        $ids = array_unique(array_column($rows, 'product_id'));
        $parents = $db->fetchAssoc($db->select()->from($products, ['entity_id', 'sku', 'type_id'])
            ->where('entity_id IN (?)', $ids));
        $parts = $db->fetchAll($db->select()->from(
            $this->resource->getTableName('kramkit_product_alert_sku'),
            ['alert_id', 'sku', 'qty']
        )->where('alert_id IN (?)', array_column($rows, 'sample_id'))->order('sku ASC'));
        $indexed = [];
        foreach ($parts as $part) {
            $indexed[$part['alert_id']][] = ['sku' => $part['sku'], 'qty' => (string)$part['qty']];
        }

        $children = [];
        foreach ($rows as $i => &$row) {
            $parent = $parents[$row['product_id']] ?? [];
            $row['sku'] = $parent['sku'] ?? '#' . $row['product_id'];
            $row['selection_skus'] = $indexed[$row['sample_id']] ?? [];
            $selection = json_decode($row['selection'], true);
            unset($row['selection']);
            $picks = $selection['pick'] ?? $selection;
            $ids = is_array($picks) && array_is_list($picks)
                ? array_values(array_filter($picks, static fn(mixed $id): bool => is_int($id) && $id > 0))
                : [];
            $type = $parent['type_id'] ?? '';
            $row['option_ids'] = in_array($type, ['bundle', 'downloadable'], true) ? $ids : [];
            if (!$row['selection_skus'] && in_array($type, ['grouped', 'configurable'], true) && $ids) {
                $children[$i] = $ids[0];
            }
        }
        unset($row);
        if ($children) {
            $skus = $db->fetchPairs($db->select()->from($products, ['entity_id', 'sku'])
                ->where('entity_id IN (?)', array_values($children)));
            foreach ($children as $i => $childId) {
                if ($childId > 0) {
                    $rows[$i]['selection_skus'] = [['sku' => $skus[$childId] ?? '#' . $childId, 'qty' => '1.0000']];
                }
            }
        }
        return $rows;
    }
}
