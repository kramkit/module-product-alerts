<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Account;

use Magento\Customer\Controller\AccountInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index implements AccountInterface, HttpGetActionInterface
{
    /**
     * Prepare the My Alerts account page.
     *
     * @param PageFactory $pages
     */
    public function __construct(private readonly PageFactory $pages)
    {
    }

    /**
     * Render the private My Alerts page.
     *
     * @return Page
     */
    public function execute(): Page
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('My Alerts'));
        $page->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        return $page;
    }
}
