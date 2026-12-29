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

class Update implements ResolverInterface
{
    /**
     * Prepare GraphQL updates for authenticated customers.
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
    ): array {
        $customerId = $this->customer->id($context);
        $input = $args['input'];
        $action = strtolower($input['action']);
        $extraFields = match ($action) {
            'edit' => ['kind', 'threshold', 'review'],
            'reminder' => ['remind'],
            default => [],
        };
        if (array_diff(array_keys($input), ['id', 'revision', 'action', ...$extraFields])) {
            throw new GraphQlInputException(__('Provide only the fields required for the selected alert action.'));
        }

        try {
            $scope = $this->manager->account($customerId, (string)$input['id']);
            return $this->manager->change($scope, (int)$input['revision'], $action, $input);
        } catch (LocalizedException $e) {
            throw new GraphQlInputException(new Phrase($e->getRawMessage(), $e->getParameters()));
        }
    }
}
