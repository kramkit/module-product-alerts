<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Resolver;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\GraphQl\Model\Query\ContextInterface;

class Customer
{
    /**
     * Read the authenticated customer from the GraphQL context.
     *
     * @param mixed $context
     * @return int
     * @throws GraphQlAuthorizationException
     */
    public function id($context): int
    {
        if (!$context instanceof ContextInterface
            || $context->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER
            || !$context->getExtensionAttributes()->getIsCustomer()
            || (int)$context->getUserId() <= 0
        ) {
            throw new GraphQlAuthorizationException(__('Sign in with a customer account to manage product alerts.'));
        }
        return (int)$context->getUserId();
    }
}
