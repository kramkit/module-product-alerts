<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Tracking;

use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\Config;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;

class Links
{
    /**
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Generate a direct product link or a consented store-local click URL.
     *
     * @param Offer $offer
     * @param array $row
     * @param string $email
     */
    public function product(Offer $offer, array $row, #[\SensitiveParameter] string $email): array
    {
        $selection = $this->safe($offer->buyRequest);
        $fragment = $selection ? '#alert=' . rawurlencode(json_encode($selection, JSON_THROW_ON_ERROR)) : '';
        $url = $offer->url . $fragment;
        if (!$row['tracking'] || !$this->config->flag('tracking', (int)$row['store_id'])
            || isset($offer->selection['options']) || isset($offer->selection['giftcard_amount'])
        ) {
            return [$url, []];
        }
        $token = bin2hex(random_bytes(32));
        $link = $this->stores->getStore()->getUrl('productalerts/alert/visit', [
            '_nosid' => true, '_scope_to_url' => true, '_query' => ['t' => $token, 'id' => $offer->productId],
        ]);
        return [$link . $fragment, [
            'click_hash' => hash('sha256', $token),
            'recipient_key' => $this->encryptor->hash('alert-order|' . strtolower(trim($email))),
            'match_request' => json_encode($selection, JSON_THROW_ON_ERROR),
        ]];
    }

    /**
     * Return only catalog IDs and quantities. Never include personalization or customer input text.
     *
     * @param array $request
     */
    private function safe(array $request): array
    {
        $values = array_intersect_key($request, array_flip([
            'qty', 'options', 'bundle_option', 'bundle_option_qty', 'super_attribute', 'super_group', 'links',
        ]));
        array_walk_recursive($values, static function ($value): void {
            if (!is_numeric($value) || (float)$value < 0) {
                throw new \InvalidArgumentException('Unexpected purchase selection.');
            }
        });
        return $values;
    }
}
