<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Resolver;

use KramKit\ProductAlerts\Model\Management\Manager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class Cancel implements ResolverInterface
{
    /**
     * Prepare GraphQL cancellation for authenticated customers.
     *
     * @param Customer $customer
     * @param Manager $manager
     */
    public function __construct(
        private readonly Customer $customer,
        private readonly Manager $manager
    ) {
    }

    /**
     * @inheritdoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ): bool {
        $customerId = $this->customer->id($context);
        try {
            $scope = $this->manager->account($customerId, (string)$args['id']);
            $this->manager->change($scope, (int)$args['revision'], 'cancel');
            return true;
        } catch (LocalizedException $e) {
            throw new GraphQlInputException(new Phrase($e->getRawMessage(), $e->getParameters()));
        }
    }
}
