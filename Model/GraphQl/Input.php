<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\GraphQl;

use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;

class Input
{
    /**
     * Read the authenticated customer identity from Magento GraphQL context.
     *
     * @param ContextInterface $context
     */
    public function account(ContextInterface $context): ?int
    {
        return $context->getExtensionAttributes()->getIsCustomer() ? (int)$context->getUserId() : null;
    }

    /**
     * Decode a bounded selection document for server-side catalog validation.
     *
     * @param array $args
     */
    public function selection(array $args): array
    {
        $raw = $args['selection'] ?? '[]';
        $values = strlen($raw) <= 16384 ? json_decode($raw, true, 8) : null;
        if (!is_array($values) || (int)$args['product_id'] < 1) {
            throw new GraphQlInputException(__('Choose a valid product and selection.'));
        }
        return $values;
    }
}
