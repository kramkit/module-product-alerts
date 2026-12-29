<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Alerts;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Model\StoreManagerInterface;

class Manager
{
    /**
     * Manage requests in the current storefront.
     *
     * @param StoreManagerInterface $stores
     * @param Requests $requests
     * @param View $view
     * @param Editor $editor
     * @param Alerts $alerts
     * @param RemoteAddress $address
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Requests $requests,
        private readonly View $view,
        private readonly Editor $editor,
        private readonly Alerts $alerts,
        private readonly RemoteAddress $address
    ) {
    }

    /**
     * Bind the authenticated account and alert ID to this storefront.
     *
     * @param int $customerId
     * @param string $id
     * @return Scope|null
     */
    public function account(int $customerId, string $id): ?Scope
    {
        return $this->scope($customerId, $id);
    }

    /**
     * Bind the guest link to this storefront.
     *
     * @param string $token
     * @return Scope|null
     */
    public function guest(#[\SensitiveParameter] string $token): ?Scope
    {
        return $this->scope(null, $token);
    }

    /**
     * Return the visible details of an authorized current request.
     *
     * @param Scope|null $scope
     * @return array|null
     */
    public function get(?Scope $scope): ?array
    {
        $row = $scope === null ? null : $this->requests->find($scope);
        return $row === null ? null : $this->view->present($row);
    }

    /**
     * List the customer’s current requests in this storefront.
     *
     * @param int $customerId
     * @param int $page
     * @param int $size
     * @return array
     * @throws LocalizedException
     */
    public function page(int $customerId, int $page, int $size): array
    {
        $storeId = $this->storeId();
        if ($storeId <= 0 || $customerId <= 0 || $page < 1 || $page > 10000 || $size < 1 || $size > 25) {
            throw new LocalizedException(__('Choose a page from 1 through 10000 and a page size from 1 through 25.'));
        }
        $result = $this->requests->page($storeId, $customerId, $page, $size);
        return [
            'items' => array_map($this->view->present(...), $result['rows']),
            'total_count' => $result['total_count'],
            'page_info' => [
                'current_page' => $page,
                'page_size' => $size,
                'total_pages' => (int)ceil($result['total_count'] / $size),
            ],
        ];
    }

    /**
     * Update a specific authorized version. A successful cancellation returns no alert.
     *
     * @param Scope|null $scope
     * @param int $revision
     * @param string $action
     * @param array $input
     * @return array|null
     * @throws LocalizedException
     */
    public function change(?Scope $scope, int $revision, string $action, array $input = []): ?array
    {
        if ($scope === null || $scope->storeId !== $this->storeId()) {
            $this->unavailable();
        }

        if ($scope->customerId !== null) {
            $this->limitAccount($scope->customerId, 'change', 60);
        } elseif (!$this->alerts->allow('management-ip|' . $this->address->getRemoteAddress(), 60)) {
            throw new LocalizedException(__('Too many alert requests. Try again later.'));
        }
        $row = $this->requests->find($scope);
        if ($row === null || $row['status'] === 'sending') {
            $this->unavailable();
        }
        if ((int)$row['revision'] !== $revision) {
            $this->changed();
        }
        if ($action === 'cancel') {
            if (!$this->requests->remove($scope, $row)) {
                $this->changed();
            }
            return null;
        }
        if ($action === 'edit' && in_array($row['status'], ['active', 'paused'], true)) {
            return $this->view->present($this->editor->edit($scope, $row, $input));
        }

        $fields = match (true) {
            $action === 'pause' && $row['status'] === 'active' => [
                'status' => 'paused', 'reason' => null, 'check_at' => null,
            ],
            $action === 'resume' && $row['status'] === 'paused' => [
                'status' => 'active', 'reason' => null, 'check_at' => gmdate('Y-m-d H:i:s'),
            ],
            $action === 'reminder' && is_bool($input['remind'] ?? null) => ['remind' => (int)$input['remind']],
            default => throw new LocalizedException(__('This action is unavailable for the alert.')),
        };

        if ($action === 'reminder' && (int)$row['remind'] === $fields['remind']) {
            return $this->view->present($row);
        }
        if (!$this->requests->update($scope, $row, $fields)) {
            $this->changed();
        }

        return $this->view->present($fields + ['revision' => $revision + 1] + $row);
    }

    /**
     * Enforce the per-store account limit for an operation.
     *
     * @param int $customerId
     * @param string $operation
     * @param int $limit
     * @return void
     * @throws LocalizedException
     */
    public function limitAccount(int $customerId, string $operation, int $limit): void
    {
        if ($customerId <= 0
            || !$this->alerts->allow('management|' . $operation . '|' . $this->storeId() . '|' . $customerId, $limit)
        ) {
            throw new LocalizedException(__('Too many alert requests. Try again later.'));
        }
    }

    /**
     * Resolve a validated scope for a storefront request.
     *
     * @param int|null $customerId
     * @param string $identifier
     * @return Scope|null
     */
    private function scope(?int $customerId, #[\SensitiveParameter] string $identifier): ?Scope
    {
        $storeId = $this->storeId();
        try {
            return new Scope($storeId, $customerId, $identifier);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Use the active storefront as the scope for management.
     *
     * @return int
     */
    private function storeId(): int
    {
        $store = $this->stores->getStore();
        return $store->getIsActive() ? (int)$store->getId() : 0;
    }

    /**
     * Reject a change based on an outdated version.
     *
     * @return never
     * @throws LocalizedException
     */
    private function changed(): never
    {
        throw new LocalizedException(__('This alert has changed. Reload it and try again.'));
    }

    /**
     * Return the same error for missing and inaccessible requests.
     *
     * @return never
     * @throws LocalizedException
     */
    private function unavailable(): never
    {
        throw new LocalizedException(__('This alert is unavailable.'));
    }
}
