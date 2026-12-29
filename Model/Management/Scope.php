<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use InvalidArgumentException;

/**
 * Identifies one request in a storefront by its authenticated owner or guest link.
 */
class Scope
{
    /**
     * @var string|null The canonical account alert ID.
     */
    public readonly ?string $alertId;

    /**
     * @var string|null The digest of the guest link token.
     */
    public readonly ?string $cancelHash;

    /**
     * Validate the account alert ID or hash the raw guest link token.
     *
     * @param int $storeId
     * @param int|null $customerId
     * @param string $identifier Alert ID for a customer or the raw token for a guest.
     * @throws InvalidArgumentException
     */
    public function __construct(
        public readonly int $storeId,
        public readonly ?int $customerId,
        #[\SensitiveParameter] string $identifier
    ) {
        if ($storeId <= 0) {
            throw new InvalidArgumentException('Invalid alert store.');
        }

        if ($customerId === null) {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $identifier)) {
                throw new InvalidArgumentException('Invalid guest alert token.');
            }
            $this->alertId = null;
            $this->cancelHash = hash('sha256', $identifier);
            return;
        }

        if ($customerId <= 0 || !preg_match('/\A[1-9][0-9]{0,19}\z/', $identifier)
            || (strlen($identifier) === 20 && strcmp($identifier, '18446744073709551615') > 0)
        ) {
            throw new InvalidArgumentException('Invalid account alert identity.');
        }
        $this->alertId = $identifier;
        $this->cancelHash = null;
    }
}
