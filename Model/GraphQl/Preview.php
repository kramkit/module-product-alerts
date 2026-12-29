<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\GraphQl;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Config;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

class Preview implements ResolverInterface
{
    /**
     * @param Input $input
     * @param Config $config
     * @param Catalog $catalog
     * @param CustomerRepositoryInterface $customers
     * @param Alerts $alerts
     * @param RemoteAddress $remote
     */
    public function __construct(
        private readonly Input $input,
        private readonly Config $config,
        private readonly Catalog $catalog,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Alerts $alerts,
        private readonly RemoteAddress $remote
    ) {
    }

    /**
     * Return a rate-limited selection review in the caller’s store and account.
     *
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array|null $args
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $store = (int)$context->getExtensionAttributes()->getStore()->getId();
        $id = $this->input->account($context);
        if (!$this->config->enabled($store)
            || !$this->alerts->allow('preview|' . $this->remote->getRemoteAddress(), 180)
        ) {
            throw new GraphQlInputException(__('Product alerts are currently unavailable.'));
        }
        try {
            $group = $id ? (int)$this->customers->getById($id)->getGroupId() : 0;
            $offer = $this->catalog->resolve((int)$args['product_id'], $this->input->selection($args), $group, $id);
        } catch (\InvalidArgumentException | \Magento\Framework\Exception\NoSuchEntityException) {
            throw new GraphQlInputException(__('This selection is unavailable.'));
        }
        $price = $this->config->enabled($store, 'drop') && (float)$offer->price > 0;
        return [
            'label' => $offer->label, 'price' => $price ? $offer->price : null, 'currency' => $offer->currency,
            'salable' => $offer->salable, 'review' => $offer->review(),
            'stock_enabled' => !$offer->salable && $this->config->enabled($store, 'stock'),
            'price_enabled' => $price,
        ];
    }
}
