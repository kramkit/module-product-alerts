<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Adminhtml\Delivery;

use KramKit\ProductAlerts\Model\Operations\DeliveryReport;
use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator;

class Review extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductAlerts::review_delivery';

    /**
     * @param Action\Context $context
     * @param DeliveryReport $delivery
     * @param Validator $formKey
     */
    public function __construct(
        Action\Context $context,
        private readonly DeliveryReport $delivery,
        private readonly Validator $formKey
    ) {
        parent::__construct($context);
    }

    /**
     * Require access to the ledger and its review action.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_ProductAlerts::operations');
    }

    /**
     * Record the acknowledgment for an uncertain handoff.
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setPath('kramkit_alerts/operations/index', [
            '_query' => ['delivery_status' => 'uncertain'],
        ]);
        $id = $this->getRequest()->getParam('alert_id');
        if (!$this->formKey->validate($this->getRequest())
            || !is_scalar($id)
            || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            || $this->getRequest()->getParam('acknowledge') !== '1'
        ) {
            $this->messageManager->addErrorMessage(__('Select the acknowledgment and submit the review again.'));
            return $redirect;
        }
        if ($this->delivery->review((int)$id)) {
            $this->messageManager->addSuccessMessage(__('The uncertain handoff was marked reviewed.'));
        } else {
            $this->messageManager->addNoticeMessage(__('This handoff is no longer awaiting review.'));
        }
        return $redirect;
    }
}
