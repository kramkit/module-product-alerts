<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Demand as Report;
use KramKit\ProductAlerts\Model\Operations\DemandFilters;
use Magento\Backend\Block\Template;

class Demand extends Template
{
    /**
     * @param Template\Context $context
     * @param Report $report
     * @param DemandFilters $filterValidator
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Report $report,
        private readonly DemandFilters $filterValidator,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Collect the filtered demand report and store scope choices.
     */
    public function report(): array
    {
        try {
            $report = $this->report->report(0, $this->getRequest()->getParams());
        } catch (InvalidArgumentException) {
            $report = [
                'filters' => $this->filterValidator->fromInput([]),
                'totals' => [],
                'rows' => [],
                'has_more' => false,
                'invalid' => true,
            ];
        }
        return $report + [
            'stores' => $this->_storeManager->getStores(),
            'websites' => $this->_storeManager->getWebsites(),
        ];
    }

    /**
     * Return the display labels for request statuses.
     */
    public function states(): array
    {
        return [
            'pending' => __('Awaiting confirmation'),
            'active' => __('Confirmed and waiting'),
            'paused' => __('Paused by shopper'),
            'sending' => __('Sending'),
            'sent' => __('Handed to transport'),
            'uncertain' => __('Delivery uncertain'),
            'failed' => __('Delivery failed'),
        ];
    }

    /**
     * Return the display labels for alert conditions.
     */
    public function kinds(): array
    {
        return [
            'stock' => __('Restock'), 'drop' => __('Any price drop'),
            'target' => __('Target price'), 'percent' => __('Percentage drop'),
        ];
    }

    /**
     * Explain the decisions recorded by the alert worker.
     */
    public function reasons(): array
    {
        return [
            'unchecked' => __('Waiting for first check'),
            'unavailable' => __('Selection unavailable'),
            'unchanged' => __('No price drop'),
            'above_target' => __('Threshold not met'),
            'disabled' => __('Alerts disabled for this store or channel'),
            'account_changed' => __('Account details changed'),
            'offer_changed' => __('Selection or price context changed'),
            'selection_unavailable' => __('Check product assignment or options'),
            'evaluation_error' => __('Check application logs'),
            'stock_budget' => __('Replenishment budget reached'),
            'recipient_limit' => __('Recipient limit reached'),
            'delivery_retry' => __('Waiting for a transport retry'),
            'delivery_failed' => __('Delivery attempts exhausted'),
            'restricted' => __('Catalog or price access could not be verified'),
            'native_enabled' => __('Magento native alerts are enabled for the channel'),
        ];
    }

    /**
     * Build a demand page URL that preserves the active filters.
     *
     * @param array $filters
     * @param int $page
     */
    public function pageUrl(array $filters, int $page): string
    {
        $filters['p'] = $page;
        return $this->getUrl('*/*/index', ['_query' => array_filter(
            $filters,
            static fn(mixed $value): bool => $value !== null
        )]);
    }
}
