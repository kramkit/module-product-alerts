<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Block\Account;

use KramKit\ProductAlerts\Model\Management\Manager;
use Magento\Customer\Model\Session;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;

class Alerts extends Template
{
    /**
     * Prepare alert data and controls for the customer account.
     *
     * @param Template\Context $context
     * @param Session $session
     * @param Manager $manager
     * @param FormKey $formKey
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Session $session,
        private readonly Manager $manager,
        private readonly FormKey $formKey,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Read the account’s current alert page.
     *
     * @return array
     */
    public function getAlerts(): array
    {
        if (!$this->session->isLoggedIn()) {
            return ['items' => [], 'page_info' => ['current_page' => 1, 'total_pages' => 0]];
        }

        $page = $this->getRequest()->getParam('p');
        $page = is_string($page) && preg_match('/\A[1-9][0-9]{0,4}\z/', $page) ? (int)$page : 1;
        return $this->manager->page((int)$this->session->getCustomerId(), min(10000, $page), 10);
    }

    /**
     * Render the controls for one account alert.
     *
     * @param array $alert
     * @return string
     */
    public function getActions(array $alert): string
    {
        $block = $this->getChildBlock('actions');
        $block->setData('controls', [
            'alert' => $alert,
            'form_key' => $this->formKey->getFormKey(),
            'post_url' => $this->getUrl('productalerts/account/save', ['_scope_to_url' => true]),
        ]);
        return $block->toHtml();
    }
}
