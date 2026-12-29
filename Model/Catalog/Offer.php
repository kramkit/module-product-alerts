<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Catalog;

class Offer
{
    /**
     * Capture the reviewed selection and its current comparison context.
     *
     * @param int $productId
     * @param array $selection
     * @param string $key
     * @param string $label
     * @param bool $salable
     * @param string|null $price
     * @param string $currency
     * @param string $url
     * @param array<string,float> $quantities Combined inventory quantities keyed by SKU.
     * @param list<string> $components
     * @param bool $taxIncluded
     * @param array $buyRequest
     */
    public function __construct(
        public readonly int $productId,
        public readonly array $selection,
        public readonly string $key,
        public readonly string $label,
        public readonly bool $salable,
        public readonly ?string $price,
        public readonly string $currency,
        public readonly string $url,
        public readonly array $quantities = [],
        public readonly array $components = [],
        public readonly bool $taxIncluded = false,
        public readonly array $buyRequest = []
    ) {
    }

    /**
     * Detect changes between the selection review and the server-side submission.
     */
    public function review(): string
    {
        return hash('sha256', json_encode([
            $this->productId, $this->key, $this->currency, $this->price, $this->salable,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Format the base currency amount without padding fractional zeros.
     */
    public function formattedPrice(): string
    {
        if ($this->price === null) {
            return '';
        }
        $amount = str_contains($this->price, '.') ? rtrim(rtrim($this->price, '0'), '.') : $this->price;
        return $this->currency . ' ' . $amount;
    }
}
