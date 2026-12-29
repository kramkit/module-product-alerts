<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Controller\Alert;

use KramKit\ProductAlerts\Model\Config;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Store\Model\StoreManagerInterface;

class Visit implements HttpGetActionInterface
{
    /**
     * @param ResourceConnection $resource
     * @param Http $request
     * @param Config $config
     * @param StoreManagerInterface $stores
     * @param RedirectFactory $redirects
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Http $request,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly RedirectFactory $redirects
    ) {
    }

    /**
     * Record the first eligible click and redirect within this store.
     */
    public function execute()
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $id = (int)$this->request->getParam('id');
        $token = $this->request->getParam('t');
        if ($this->request->isGet() && $this->config->flag('tracking', $storeId)
            && is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
        ) {
            $this->resource->getConnection()->update(
                $this->resource->getTableName('kramkit_product_alert_delivery'),
                ['clicked_at' => gmdate('Y-m-d H:i:s')],
                [
                    'store_id = ?' => $storeId, 'product_id = ?' => $id, 'status = ?' => 'sent',
                    'click_hash = ?' => hash('sha256', $token), 'clicked_at IS NULL',
                    'updated_at >= ?' => gmdate('Y-m-d H:i:s', time() - 7 * 86400),
                ]
            );
        }
        return $this->redirects->create()->setHeader('Cache-Control', 'no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setPath('catalog/product/view', ['id' => $id, '_nosid' => true]);
    }
}
