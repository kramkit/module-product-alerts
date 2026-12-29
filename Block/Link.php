<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Block;

use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Config;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;

class Link extends Template
{
    /**
     * @param Template\Context $context
     * @param Registry $registry
     * @param Config $config
     * @param Catalog $catalog
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Registry $registry,
        private readonly Config $config,
        private readonly Catalog $catalog,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return a store-scoped entry point that contains no shopper data.
     */
    public function alertUrl(): ?string
    {
        $product = $this->registry->registry('current_product');
        if (!$product || !$this->catalog->supports((string)$product->getTypeId())
            || !$this->config->enabled((int)$this->_storeManager->getStore()->getId())
        ) {
            return null;
        }
        return $this->getUrl('productalerts/alert/index', ['id' => (int)$product->getId(), '_nosid' => true]);
    }
}
