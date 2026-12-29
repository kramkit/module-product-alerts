<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Api;

/** Permissions must describe the explicitly supplied shopper and store. */
class AccessDecision
{
    /**
     * Capture viewing, purchasing and price visibility granted by a policy.
     *
     * @param bool $canView
     * @param bool $canPurchase
     * @param bool $canSeePrice
     */
    public function __construct(
        public readonly bool $canView,
        public readonly bool $canPurchase,
        public readonly bool $canSeePrice
    ) {
    }
}
