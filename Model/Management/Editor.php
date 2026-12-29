<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Catalog\Offer;
use KramKit\ProductAlerts\Model\Mailer;
use KramKit\ProductAlerts\Model\Message;
use KramKit\ProductAlerts\Model\Rule\Evaluator;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Editor
{
    /**
     * Prepare condition validation, persistence and reconfirmation.
     *
     * @param Alerts $alerts
     * @param Requests $requests
     * @param View $view
     * @param Evaluator $rules
     * @param CustomerRepositoryInterface $customers
     * @param EncryptorInterface $encryptor
     * @param Mailer $mailer
     * @param Message $message
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Alerts $alerts,
        private readonly Requests $requests,
        private readonly View $view,
        private readonly Evaluator $rules,
        private readonly CustomerRepositoryInterface $customers,
        private readonly EncryptorInterface $encryptor,
        private readonly Mailer $mailer,
        private readonly Message $message,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Replace the condition on the exact selection and require renewed consent.
     *
     * @param Scope $scope
     * @param array $row
     * @param array $input
     * @return array The updated pending row for the account response.
     * @throws LocalizedException
     */
    public function edit(Scope $scope, array $row, array $input): array
    {
        $kind = $input['kind'] ?? '';
        $threshold = $input['threshold'] ?? null;
        $review = $input['review'] ?? '';
        $offer = $this->view->offer($row);
        if (!$offer || !is_string($review) || !hash_equals($offer->review(), $review)) {
            throw new LocalizedException(
                __('The selection or its price changed. Reload this alert and review it again.')
            );
        }
        if (!is_string($kind) || !in_array($kind, $this->view->choices($row, $offer), true)
            || ($threshold !== null && (!is_string($threshold) || strlen($threshold) > 21))
        ) {
            throw new LocalizedException(__('Choose an available condition and enter its amount when required.'));
        }

        $baseline = $kind === 'stock' ? '0.0000' : $offer->price;
        try {
            $this->rules->validate($kind, $baseline, $threshold, $offer->salable);
            $threshold = $threshold === null ? null : $this->rules->decimal($threshold);
        } catch (InvalidArgumentException) {
            throw new LocalizedException(
                __('Choose a target below the comparison price or enter a discount above 0 and up to 100%.')
            );
        }
        if ($kind === $row['kind'] && $threshold === $row['threshold'] && $baseline === $row['baseline']) {
            throw new LocalizedException(__('Choose a different condition to update this alert.'));
        }

        $email = $this->encryptor->decrypt($row['recipient']);
        if ($scope->customerId !== null
            && strcasecmp($email, (string)$this->customers->getById($scope->customerId)->getEmail()) !== 0
        ) {
            throw new LocalizedException(
                __('Your account email changed. Create an alert for your current email address.')
            );
        }
        if (!$this->alerts->allow('email|' . strtolower($email), 6)) {
            throw new LocalizedException(__('Too many alert requests. Try again later.'));
        }

        $confirm = bin2hex(random_bytes(32));
        $cancel = bin2hex(random_bytes(32));
        $key = [
            $scope->storeId,
            $scope->customerId,
            strtolower($email),
            $offer->key,
            $offer->currency,
            $kind,
            $threshold,
        ];
        $fields = [
            'kind' => $kind,
            'threshold' => $threshold,
            'baseline' => $baseline,
            'status' => 'pending',
            'reason' => null,
            'confirmed_at' => null,
            'check_at' => null,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
            'reminded_at' => null,
            'confirm_hash' => hash('sha256', $confirm),
            'cancel_hash' => hash('sha256', $cancel),
            'request_key' => $this->encryptor->hash(json_encode($key, JSON_THROW_ON_ERROR)),
        ];

        try {
            $this->requests->purgeExpiredIdentity($fields['request_key']);
            if (!$this->requests->update($scope, $row, $fields)) {
                throw new LocalizedException(__('This alert has changed. Reload it and try again.'));
            }
        } catch (DuplicateException) {
            throw new LocalizedException(__('You already have an alert for this condition and selection.'));
        }

        $pending = $fields + $row;
        $pending['revision'] = (int)$row['revision'] + 1;
        try {
            $this->sendConfirmation($scope, $pending, $offer, $email, $confirm, $cancel);
        } catch (\Throwable $e) {
            $this->logger->error('Unable to send product alert edit confirmation.', ['type' => $e::class]);
            // The guest's newly issued digest is required to restore the pending row.
            $pendingScope = $scope->customerId === null ? new Scope($scope->storeId, null, $cancel) : $scope;
            try {
                $this->requests->update($pendingScope, $pending, array_intersect_key($row, $fields));
            } catch (DuplicateException) {
                // A concurrent subscription reused the original identity while confirmation was attempted.
                $this->requests->remove($pendingScope, $pending);
            }
            throw new LocalizedException(__('We could not send a confirmation email. Reload the alert and try again.'));
        }
        return $pending;
    }

    /**
     * Send fresh confirmation and cancellation links for the edited alert.
     *
     * @param Scope $scope
     * @param array $pending
     * @param Offer $offer
     * @param string $email
     * @param string $confirm
     * @param string $cancel
     * @return void
     */
    private function sendConfirmation(
        Scope $scope,
        array $pending,
        Offer $offer,
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $confirm,
        #[\SensitiveParameter] string $cancel
    ): void {
        $this->mailer->confirmation(
            $scope->storeId,
            $email,
            $offer->label,
            $this->message->condition($pending),
            $this->message->url('confirm', $confirm),
            $this->message->url('cancel', $cancel),
            $scope->customerId === null ? $this->message->url('manage', $cancel) : ''
        );
    }
}
