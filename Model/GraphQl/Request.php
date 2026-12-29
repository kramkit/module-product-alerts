<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\GraphQl;

use KramKit\ProductAlerts\Model\Subscribe;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class Request implements ResolverInterface
{
    /**
     * @param Input $input
     * @param Subscribe $subscribe
     */
    public function __construct(private readonly Input $input, private readonly Subscribe $subscribe)
    {
    }

    /**
     * Create a confirmed-by-email request using the authenticated account when available.
     *
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array|null $args
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        if (empty($args['consent'])) {
            throw new GraphQlInputException(__('Please consent to a confirmation and a single alert.'));
        }
        try {
            $this->subscribe->create(
                (int)$args['product_id'],
                $this->input->selection($args),
                $args['kind'],
                $args['threshold'] ?? null,
                $args['email'] ?? '',
                $args['review'],
                $this->input->account($context),
                $args['remind'] ?? false,
                false
            );
        } catch (\InvalidArgumentException | \Magento\Framework\Exception\NoSuchEntityException) {
            throw new GraphQlInputException(__('Review the selection, condition and email address.'));
        }
        return true;
    }
}
