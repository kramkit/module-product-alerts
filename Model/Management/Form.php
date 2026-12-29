<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Model\Management;

use Magento\Framework\Exception\LocalizedException;

class Form
{
    /**
     * Parse the fields submitted by the account and guest forms.
     *
     * @param array $post
     * @return array{0: int, 1: string, 2: array}
     * @throws LocalizedException
     */
    public function parse(array $post): array
    {
        $revision = $post['revision'] ?? null;
        $action = $post['operation'] ?? null;
        if (!is_string($revision) || !preg_match('/\A[0-9]{1,10}\z/', $revision) || !is_string($action)) {
            throw new LocalizedException(__('Reload the alert and try again.'));
        }

        $input = [];
        if ($action === 'edit') {
            $input = [
                'kind' => $post['kind'] ?? '',
                'threshold' => ($post['threshold'] ?? '') === '' ? null : $post['threshold'],
                'review' => $post['review'] ?? '',
            ];
        } elseif ($action === 'reminder') {
            $remind = $post['remind'] ?? null;
            if (!in_array($remind, ['0', '1'], true)) {
                throw new LocalizedException(__('Choose a reminder preference.'));
            }
            $input['remind'] = $remind === '1';
        }
        return [(int)$revision, $action, $input];
    }

    /**
     * Return the shopper’s confirmation for a completed operation.
     *
     * @param string $action
     * @return string
     */
    public function success(string $action): string
    {
        return (string)match ($action) {
            'pause' => __('Your alert is paused.'),
            'resume' => __('Your alert is active.'),
            'edit' => __('Check your email and confirm the updated alert within 24 hours.'),
            'reminder' => __('Your expiry reminder preference was saved.'),
            'cancel' => __('Your alert was removed.'),
        };
    }
}
