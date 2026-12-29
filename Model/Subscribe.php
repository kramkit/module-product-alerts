<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Rule\Evaluator;
use Magento\Customer\Model\Session;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Validator\EmailAddress;
use Magento\Store\Model\StoreManagerInterface;

class Subscribe
{
    /**
     * @param StoreManagerInterface $stores
     * @param Config $config
     * @param Session $customer
     * @param Catalog $catalog
     * @param SelectionCodec $codec
     * @param Evaluator $rules
     * @param EmailAddress $validator
     * @param EncryptorInterface $encryptor
     * @param RemoteAddress $address
     * @param Alerts $alerts
     * @param Message $message
     * @param Mailer $mailer
     * @param CustomerRepositoryInterface $customers
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Session $customer,
        private readonly Catalog $catalog,
        private readonly SelectionCodec $codec,
        private readonly Evaluator $rules,
        private readonly EmailAddress $validator,
        private readonly EncryptorInterface $encryptor,
        private readonly RemoteAddress $address,
        private readonly Alerts $alerts,
        private readonly Message $message,
        private readonly Mailer $mailer,
        private readonly CustomerRepositoryInterface $customers
    ) {
    }

    /**
     * Rebuild the reviewed offer and send a confirmation only for a new request.
     *
     * @param int $productId
     * @param array $picks
     * @param string $kind
     * @param string|null $threshold
     * @param string $email
     * @param string $review
     * @param bool $remind
     * @param bool $tracking
     */
    public function request(
        int $productId,
        array $picks,
        string $kind,
        ?string $threshold,
        #[\SensitiveParameter] string $email,
        string $review,
        bool $remind = false,
        bool $tracking = false
    ): void {
        $this->create(
            $productId,
            $picks,
            $kind,
            $threshold,
            $email,
            $review,
            $this->customer->isLoggedIn() ? (int)$this->customer->getCustomerId() : null,
            $remind,
            $tracking
        );
    }

    /**
     * Caller must derive the account from the authenticated Magento context.
     *
     * @param int $productId
     * @param array $picks
     * @param string $kind
     * @param string|null $threshold
     * @param string $email
     * @param string $review
     * @param int|null $customerId
     * @param bool $remind
     * @param bool $tracking
     */
    public function create(
        int $productId,
        array $picks,
        string $kind,
        ?string $threshold,
        #[\SensitiveParameter] string $email,
        string $review,
        ?int $customerId,
        bool $remind,
        bool $tracking
    ): void {
        $storeId = (int)$this->stores->getStore()->getId();
        $customer = $customerId ? $this->customers->getById($customerId) : null;
        $groupId = (int)($customer?->getGroupId() ?? 0);
        $email = trim((string)($customer?->getEmail() ?? $email));
        if (!$this->config->enabled($storeId, $kind) || strlen($email) > 254 || !$this->validator->isValid($email)) {
            throw new InvalidArgumentException('Invalid request.');
        }
        if (!$this->alerts->allow('ip|' . $this->address->getRemoteAddress(), 30)) {
            return;
        }
        $offer = $this->catalog->resolve($productId, $picks, $groupId, $customerId);
        if (!hash_equals($offer->review(), $review)) {
            throw new InvalidArgumentException('Selection changed.');
        }
        $baseline = $kind === 'stock' ? '0.0000' : ($offer->price ?? '');
        $this->rules->validate($kind, $baseline, $threshold, $offer->salable);
        $threshold = $threshold === null ? null : $this->rules->decimal($threshold);
        if (!$this->alerts->allow('email|' . strtolower($email), 6)) {
            return;
        }
        $confirm = bin2hex(random_bytes(32));
        $cancel = bin2hex(random_bytes(32));
        $key = [$storeId, $customerId, strtolower($email), $offer->key, $offer->currency, $kind, $threshold];
        $row = [
            'store_id' => $storeId, 'customer_id' => $customerId, 'group_id' => $groupId,
            'recipient' => $this->encryptor->encrypt($email), 'kind' => $kind,
            'product_id' => $productId, 'selection' => $this->codec->encode($offer->selection),
            'selection_key' => $offer->key, 'currency' => $offer->currency,
            'baseline' => $baseline, 'threshold' => $threshold, 'remind' => (int)$remind,
            'tracking' => (int)($tracking && $this->config->flag('tracking', $storeId)),
            'status' => 'pending', 'request_key' => $this->encryptor->hash(json_encode($key, JSON_THROW_ON_ERROR)),
            'confirm_hash' => hash('sha256', $confirm), 'cancel_hash' => hash('sha256', $cancel),
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ];
        if (!$this->alerts->insert($row, $offer->quantities)) {
            return;
        }
        try {
            $this->mailer->confirmation(
                $storeId,
                $email,
                $offer->label,
                $this->message->condition($row),
                $this->message->url('confirm', $confirm),
                $this->message->url('cancel', $cancel),
                $customerId === null ? $this->message->url('manage', $cancel) : ''
            );
        } catch (\Throwable $e) {
            $this->alerts->discardPending($row['confirm_hash']);
            throw $e;
        }
    }
}
