<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Block\Adminhtml;

use InvalidArgumentException;
use KramKit\ProductAlerts\Controller\Adminhtml\Delivery\Review;
use KramKit\ProductAlerts\Model\Operations\DeliveryReport;
use KramKit\ProductAlerts\Model\Operations\NativeAudit;
use Magento\Backend\Block\Template;

class Operations extends Template
{
    /**
     * @param Template\Context $context
     * @param DeliveryReport $delivery
     * @param NativeAudit $native
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly DeliveryReport $delivery,
        private readonly NativeAudit $native,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Collect the data needed by the Admin operations page.
     */
    public function report(): array
    {
        try {
            $report = $this->delivery->report($this->getRequest()->getParams());
        } catch (InvalidArgumentException) {
            $report = [
                'invalid' => true,
                'filters' => ['website_id' => null, 'store_id' => null, 'from' => null, 'to' => null,
                    'delivery_status' => '', 'p' => 1],
            ];
        }
        return $report + [
            'stores' => $this->_storeManager->getStores(),
            'websites' => $this->_storeManager->getWebsites(),
            'native' => $this->native->report(),
        ];
    }

    /**
     * Return the display labels for ledger statuses.
     */
    public function states(): array
    {
        return [
            'sending' => __('Sending'),
            'sent' => __('Handed to transport'),
            'uncertain' => __('Delivery uncertain'),
            'reviewed' => __('Uncertain handoff reviewed'),
            'retry' => __('Pre-handoff retry scheduled'),
            'failed' => __('Delivery failed'),
        ];
    }

    /**
     * Check whether the current role can review uncertain handoffs.
     */
    public function canReview(): bool
    {
        return $this->_authorization->isAllowed(Review::ADMIN_RESOURCE);
    }

    /**
     * Build a ledger page URL that preserves the active filters.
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
