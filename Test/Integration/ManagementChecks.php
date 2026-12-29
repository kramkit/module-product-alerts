<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Test\Integration;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Catalog\Catalog;
use KramKit\ProductAlerts\Model\Mailer;
use KramKit\ProductAlerts\Model\Management\Editor;
use KramKit\ProductAlerts\Model\Management\Manager;
use KramKit\ProductAlerts\Model\SelectionCodec;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Query\Fields;
use Magento\Framework\GraphQl\Query\QueryParser;
use Magento\Framework\GraphQl\Query\QueryProcessor;
use Magento\Framework\GraphQl\Schema\SchemaGeneratorInterface;
use Magento\Framework\GraphQl\Schema\Type\TypeRegistry;
use Magento\Framework\ObjectManagerInterface;
use Magento\GraphQl\Model\Query\Context;
use Magento\GraphQl\Model\Query\ContextExtensionFactory;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/** Run in the GraphQL area of an isolated Magento installation with cron stopped. */
class ManagementChecks
{
    private const LIST = '{ kramkitProductAlerts { items { id revision status remind edit_review } } }';
    private const UPDATE = 'mutation ($input: KramkitProductAlertUpdateInput!) {
        updateKramkitProductAlert(input: $input) { id revision status remind edit_review }
    }';
    private const CANCEL = 'mutation ($id: ID!, $revision: Int!) {
        cancelKramkitProductAlert(id: $id, revision: $revision)
    }';

    public function __construct(private readonly ObjectManagerInterface $objects)
    {
    }

    public function verify(
        int $storeId,
        int $customerId,
        int $otherCustomerId,
        int $productId,
        ?int $otherStoreId = null
    ): void {
        $this->check($customerId > 0 && $otherCustomerId > 0 && $customerId !== $otherCustomerId, 'Distinct customer fixtures');
        $this->check($otherStoreId !== $storeId, 'Distinct store fixtures');
        $resource = $this->objects->get(ResourceConnection::class);
        $stores = $this->objects->get(StoreManagerInterface::class);
        $previousStore = $stores->getStore()->getId();
        $db = $resource->getConnection();
        $table = $resource->getTableName('kramkit_product_alert');
        $this->check(!(bool)$db->fetchOne($db->select()->from($table, ['alert_id'])->limit(1)), 'Empty alert table');
        $owner = $this->context($customerId);
        $other = $this->context($otherCustomerId);
        $guest = $this->context(null);
        $db->beginTransaction();
        try {
            $stores->setCurrentStore($storeId);
            [$id, $cancel] = $this->seed($storeId, $customerId, $productId);
            $revision = $this->onlyAlert($owner, $id)['revision'];
            $this->check($this->onlyAlert($owner, $id)['status'] === 'active', 'Owner can read an active request');
            $this->check($this->data($this->graph($other, self::LIST))['kramkitProductAlerts']['items'] === [], 'Other account list isolation');
            $this->check($this->hasError($this->graph($guest, self::LIST), 'graphql-authorization'), 'Guest GraphQL list denied');
            $this->check($this->hasError(
                $this->graph($other, self::CANCEL, ['id' => $id, 'revision' => $revision]),
                'graphql-input'
            ), 'Other account cancellation denied');

            $manager = $this->objects->get(Manager::class);
            $this->check($manager->get($manager->guest($cancel)) === null, 'Account link excluded from guest preferences');
            if ($otherStoreId !== null) {
                $stores->setCurrentStore($otherStoreId);
                $this->check($this->data($this->graph($owner, self::LIST))['kramkitProductAlerts']['items'] === [], 'Store view list isolation');
                $this->check($this->hasError(
                    $this->graph($owner, self::UPDATE, ['input' => ['id' => $id, 'revision' => $revision, 'action' => 'PAUSE']]),
                    'graphql-input'
                ), 'Other store mutation denied');
                $stores->setCurrentStore($storeId);
            }

            $paused = $this->update($owner, $id, $revision, 'PAUSE');
            $this->check($paused['status'] === 'paused' && $paused['revision'] > $revision, 'Pause and revision');
            $this->check($this->hasError(
                $this->graph($owner, self::UPDATE, ['input' => ['id' => $id, 'revision' => $revision, 'action' => 'RESUME']]),
                'graphql-input'
            ), 'Stale revision denied');
            $resumed = $this->update($owner, $id, $paused['revision'], 'RESUME');
            $this->check($resumed['status'] === 'active' && $resumed['revision'] > $paused['revision'], 'Resume and revision');
            $optedIn = $this->update($owner, $id, $resumed['revision'], 'REMINDER', ['remind' => true]);
            $this->check($optedIn['remind'] === true, 'Reminder opt-in');

            [, $duplicateCancel] = $this->seed($storeId, $customerId, $productId, 'percent', '10.0000');
            $pending = $this->edit($storeId, $customerId, $id, $cancel, $duplicateCancel, $optedIn);
            $this->check($pending['remind'] === true, 'Edit retained reminder preference');
            $current = $this->onlyAlert($owner, $id);
            $this->check($current['status'] === 'active', 'Reconfirmed edit active');
            $this->check($this->data($this->graph($owner, self::CANCEL, [
                'id' => $id, 'revision' => $current['revision'],
            ]))['cancelKramkitProductAlert'] === true, 'Owner can remove request');

            [$guestId, $guestCancel] = $this->seed($storeId, null, $productId);
            $guestScope = $manager->guest($guestCancel);
            $details = $manager->get($guestScope);
            $this->check($details['id'] === $guestId, 'Guest can open manage link');
            $this->check($manager->change($guestScope, $details['revision'], 'pause')['status'] === 'paused', 'Guest can pause');
            $this->check($this->data($this->graph($owner, self::LIST))['kramkitProductAlerts']['items'] === [], 'Guest not visible in account');
            $this->check($this->objects->get(Alerts::class)->manage($storeId, 'cancel', $guestCancel), 'Legacy guest cancellation');
            $this->check($manager->get($guestScope) === null, 'Removed guest link unavailable');
        } finally {
            $db->rollBack();
            $stores->setCurrentStore($previousStore);
        }
    }

    private function seed(
        int $storeId,
        ?int $customerId,
        int $productId,
        string $kind = 'drop',
        ?string $threshold = null
    ): array {
        $customer = $customerId === null
            ? null
            : $this->objects->get(CustomerRepositoryInterface::class)->getById($customerId);
        $groupId = (int)($customer?->getGroupId() ?? 0);
        $email = (string)($customer?->getEmail() ?? 'guest@example.test');
        $offer = $this->objects->get(Catalog::class)->resolve($productId, [], $groupId, $customerId);
        $this->check($offer->price !== null && bccomp($offer->price, '0', 4) > 0, 'Positive comparison price');
        $encryptor = $this->objects->get(EncryptorInterface::class);
        $confirm = bin2hex(random_bytes(32));
        $cancel = bin2hex(random_bytes(32));
        $requestKey = $encryptor->hash(json_encode(
            [$storeId, $customerId, strtolower($email), $offer->key, $offer->currency, $kind, $threshold],
            JSON_THROW_ON_ERROR
        ));
        $alerts = $this->objects->get(Alerts::class);
        $this->check($alerts->insert([
            'store_id' => $storeId, 'customer_id' => $customerId, 'group_id' => $groupId, 'product_id' => $productId,
            'selection' => $this->objects->get(SelectionCodec::class)->encode($offer->selection),
            'selection_key' => $offer->key, 'recipient' => $encryptor->encrypt($email),
            'kind' => $kind, 'threshold' => $threshold, 'baseline' => $offer->price,
            'currency' => $offer->currency, 'status' => 'pending',
            'request_key' => $requestKey, 'confirm_hash' => hash('sha256', $confirm), 'cancel_hash' => hash('sha256', $cancel),
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        ], $offer->quantities), 'Create synthetic request');
        $this->check($alerts->manage($storeId, 'confirm', $confirm), 'Confirm original request');
        $resource = $this->objects->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $id = (string)$db->fetchOne($db->select()->from(
            $resource->getTableName('kramkit_product_alert'),
            ['alert_id']
        )->where('request_key = ?', $requestKey));
        return [$id, $cancel];
    }

    private function edit(
        int $storeId,
        int $customerId,
        string $id,
        string $oldCancel,
        string $duplicateCancel,
        array $current
    ): array {
        $mailer = new class extends Mailer {
            public string $confirmUrl = '';

            public function __construct()
            {
            }

            public function confirmation(
                int $storeId,
                #[\SensitiveParameter] string $email,
                string $label,
                string $condition,
                #[\SensitiveParameter] string $confirmUrl,
                #[\SensitiveParameter] string $cancelUrl,
                #[\SensitiveParameter] string $manageUrl = ''
            ): void {
                $this->confirmUrl = $confirmUrl;
            }
        };
        $editor = $this->objects->create(Editor::class, ['mailer' => $mailer]);
        $manager = $this->objects->create(Manager::class, ['editor' => $editor]);
        $scope = $manager->account($customerId, $id);
        $fields = ['kind' => 'percent', 'threshold' => '10', 'review' => $current['edit_review']];
        $duplicateRejected = false;
        try {
            $manager->change($scope, $current['revision'], 'edit', $fields);
        } catch (LocalizedException $e) {
            $duplicateRejected = $e->getRawMessage() === 'You already have an alert for this condition and selection.';
        }
        $this->check($duplicateRejected && $mailer->confirmUrl === '', 'Duplicate edit denial without email');
        $alerts = $this->objects->get(Alerts::class);
        $this->check($alerts->manage($storeId, 'cancel', $duplicateCancel), 'Remove matching request');
        $pending = $manager->change($scope, $current['revision'], 'edit', $fields);
        $this->check($pending['status'] === 'pending' && $pending['threshold'] === '10.0000', 'Updated condition needs confirmation');
        $this->check(!$alerts->manage($storeId, 'cancel', $oldCancel), 'Old cancellation link revoked after edit');
        parse_str((string)parse_url($mailer->confirmUrl, PHP_URL_QUERY), $params);
        $this->check(isset($params['token']) && $alerts->manage($storeId, 'confirm', $params['token']), 'Confirm edited request');
        return $pending;
    }

    private function context(?int $customerId): Context
    {
        $attributes = $this->objects->get(ContextExtensionFactory::class)->create();
        $attributes->setIsCustomer($customerId !== null);
        return new Context(
            $customerId === null ? UserContextInterface::USER_TYPE_GUEST : UserContextInterface::USER_TYPE_CUSTOMER,
            $customerId,
            $attributes
        );
    }

    private function graph(Context $context, string $query, array $variables = []): array
    {
        $parsed = $this->objects->get(QueryParser::class)->parse($query);
        $this->objects->get(Fields::class)->setQuery($parsed, $variables);
        $this->objects->get(TypeRegistry::class)->_resetState();
        $schema = $this->objects->get(SchemaGeneratorInterface::class)->generate();
        return $this->objects->get(QueryProcessor::class)->process($schema, $parsed, $context, $variables);
    }

    private function onlyAlert(Context $context, string $id): array
    {
        $items = $this->data($this->graph($context, self::LIST))['kramkitProductAlerts']['items'];
        $this->check(count($items) === 1 && $items[0]['id'] === $id, 'Customer sees only their alert');
        return $items[0];
    }

    private function update(Context $context, string $id, int $revision, string $action, array $extra = []): array
    {
        return $this->data($this->graph($context, self::UPDATE, [
            'input' => ['id' => $id, 'revision' => $revision, 'action' => $action] + $extra,
        ]))['updateKramkitProductAlert'];
    }

    private function hasError(array $response, string $category): bool
    {
        return ($response['errors'][0]['extensions']['category'] ?? null) === $category;
    }

    private function data(array $response): array
    {
        if (!empty($response['errors'])) {
            throw new RuntimeException('GraphQL operation failed: ' . $response['errors'][0]['message']);
        }
        return $response['data'];
    }

    private function check(bool $result, string $step): void
    {
        if (!$result) {
            throw new RuntimeException($step . ' failed.');
        }
    }
}
