<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\Config;
use KramKit\ProductAlerts\Model\Message;
use KramKit\ProductAlerts\Model\SelectionCodec;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;

class View
{
    /**
     * Resolve selections for shopper-facing management views.
     *
     * @param Catalog $catalog
     * @param SelectionCodec $selections
     * @param Config $config
     * @param CustomerRepositoryInterface $customers
     * @param Message $message
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly SelectionCodec $selections,
        private readonly Config $config,
        private readonly CustomerRepositoryInterface $customers,
        private readonly Message $message,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Recheck scope, price visibility and the exact stored relationship for display or editing.
     *
     * @param array $row
     * @return Offer|null
     */
    public function offer(array $row): ?Offer
    {
        try {
            $customerId = $row['customer_id'] === null ? null : (int)$row['customer_id'];
            if ($customerId !== null
                && (int)$this->customers->getById($customerId)->getGroupId() !== (int)$row['group_id']
            ) {
                return null;
            }
            $offer = $this->catalog->resolve(
                (int)$row['product_id'],
                $this->selections->decode($row['selection']),
                (int)$row['group_id'],
                $customerId
            );
            return hash_equals($row['selection_key'], $offer->key) && $row['currency'] === $offer->currency
                ? $offer
                : null;
        } catch (InvalidArgumentException | NoSuchEntityException) {
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('Unable to review product alert selection.', ['type' => $e::class]);
            return null;
        }
    }

    /**
     * Only offer conditions that can be consented to for the current catalog context.
     *
     * @param array $row
     * @param Offer|null $offer
     * @return string[]
     */
    public function choices(array $row, ?Offer $offer): array
    {
        if (!$offer || !in_array($row['status'], ['active', 'paused'], true)) {
            return [];
        }
        $storeId = (int)$row['store_id'];
        $kinds = [];
        if (!$offer->salable && $this->config->enabled($storeId, 'stock')) {
            $kinds[] = 'stock';
        }
        if ($offer->price !== null && bccomp($offer->price, '0', 4) > 0 && $this->config->enabled($storeId, 'drop')) {
            array_push($kinds, 'drop', 'target', 'percent');
        }
        return $kinds;
    }

    /**
     * Prepare shopper-facing fields. This is the only representation sent to the frontend.
     *
     * @param array $row
     * @return array
     */
    public function present(array $row): array
    {
        $offer = $this->offer($row);
        $choices = $this->choices($row, $offer);
        $showPrice = $offer?->price !== null;
        $showCondition = $row['kind'] === 'stock' || $showPrice;
        return [
            'id' => (string)$row['alert_id'],
            'revision' => (int)$row['revision'],
            'label' => $offer?->label ?? (string)__('Product selection unavailable'),
            'kind' => $row['kind'],
            'threshold' => $showPrice ? $row['threshold'] : null,
            'condition' => $showCondition ? $this->message->condition($row) : (string)__('Price condition unavailable'),
            'status' => $row['status'],
            'status_label' => (string)match ($row['status']) {
                'pending' => __('Email confirmation required'),
                'active' => __('Active'),
                'paused' => __('Paused'),
                'sending' => __('Sending'),
            },
            'remind' => (bool)$row['remind'],
            'reminded' => $row['reminded_at'] !== null,
            'expires_at' => str_replace(' ', 'T', $row['expires_at']) . 'Z',
            'edit_review' => $choices ? $offer->review() : null,
            'edit_kinds' => $choices,
            'comparison_price' => array_intersect($choices, ['drop', 'target', 'percent']) ? $offer->price : null,
            'currency' => $showPrice ? $offer->currency : null,
        ];
    }
}
