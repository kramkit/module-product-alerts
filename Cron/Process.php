<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Cron;

use KramKit\ProductAlerts\Model\Alerts;
use KramKit\ProductAlerts\Model\Config;
use KramKit\ProductAlerts\Model\Delivery\Budget;
use KramKit\ProductAlerts\Model\Delivery\Changes;
use KramKit\ProductAlerts\Model\Delivery\Ledger;
use KramKit\ProductAlerts\Model\Delivery\Reminders;
use KramKit\ProductAlerts\Model\Delivery\Review;
use KramKit\ProductAlerts\Model\Mailer;
use KramKit\ProductAlerts\Model\Message;
use KramKit\ProductAlerts\Model\Rule\Evaluator;
use KramKit\ProductAlerts\Model\Tracking\Links;
use Magento\Framework\App\Area;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\App\Emulation;
use Psr\Log\LoggerInterface;

class Process
{
    private const LOCK = 'kramkit_product_alert_dispatch';

    /**
     * @param Alerts $alerts
     * @param Config $config
     * @param Review $review
     * @param EncryptorInterface $encryptor
     * @param Evaluator $rules
     * @param Emulation $emulation
     * @param Mailer $mailer
     * @param Message $message
     * @param LoggerInterface $logger
     * @param LockManagerInterface $locks
     * @param Changes $changes
     * @param Budget $budget
     * @param Ledger $ledger
     * @param Links $links
     * @param Reminders $reminders
     */
    public function __construct(
        private readonly Alerts $alerts,
        private readonly Config $config,
        private readonly Review $review,
        private readonly EncryptorInterface $encryptor,
        private readonly Evaluator $rules,
        private readonly Emulation $emulation,
        private readonly Mailer $mailer,
        private readonly Message $message,
        private readonly LoggerInterface $logger,
        private readonly LockManagerInterface $locks,
        private readonly Changes $changes,
        private readonly Budget $budget,
        private readonly Ledger $ledger,
        private readonly Links $links,
        private readonly Reminders $reminders
    ) {
    }

    /**
     * Run one bounded reconciliation under an installation-wide worker lock.
     */
    public function execute(): void
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $this->alerts->cleanup();
            $this->changes->wake();
            $end = microtime(true) + 45;
            for ($page = 0; $page < 200; ++$page) {
                if (microtime(true) >= $end) {
                    break;
                }
                $rows = $this->alerts->due();
                $waiting = $decisions = [];
                foreach ($rows as $row) {
                    if (microtime(true) >= $end) {
                        break;
                    }
                    try {
                        $reason = $this->process($row, $decisions);
                    } catch (\Throwable $e) {
                        $reason = 'evaluation_error';
                        $this->failure('Product alert evaluation failed.', $row, $e);
                    }
                    if ($reason !== null) {
                        $waiting[$reason][$row['revision']][] = (int)$row['alert_id'];
                    }
                }
                foreach ($waiting as $reason => $revisions) {
                    foreach ($revisions as $revision => $ids) {
                        $this->alerts->postponeMany($ids, $reason, (int)$revision);
                    }
                }
                if (count($rows) < 500) {
                    break;
                }
            }
            $this->reminders->execute();
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Reuse negative decisions only within this page. Every potential send gets a fresh offer.
     *
     * @param array $row
     * @param array $decisions
     */
    private function process(array $row, array &$decisions): ?string
    {
        $id = (int)$row['alert_id'];
        $store = (int)$row['store_id'];
        $kind = $row['kind'];
        if (!$this->config->enabled($store, $kind) || !$this->mailer->enabled($store)) {
            return 'disabled';
        }
        $key = hash('sha256', json_encode([
            $store, $row['product_id'], $row['selection_key'], $row['selection'], $row['group_id'],
            $row['customer_id'], $row['currency'], $row['baseline'], $kind, $row['threshold'],
        ], JSON_THROW_ON_ERROR));
        if ($row['indexed'] && isset($decisions[$key])) {
            return $decisions[$key];
        }
        $email = $this->encryptor->decrypt($row['recipient']);
        if (!$this->review->eligible($row, $email)) {
            return 'account_changed';
        }
        $this->emulation->startEnvironmentEmulation($store, Area::AREA_FRONTEND, true);
        try {
            $offer = $this->review->resolve($row);
            if ($offer->key !== $row['selection_key']
                || ($kind !== 'stock' && ($offer->currency !== $row['currency'] || $offer->price === null))
            ) {
                return $decisions[$key] = 'offer_changed';
            }
            if (!$row['indexed']) {
                $this->alerts->index($id, $offer->quantities);
            }
            $reason = $this->rules->evaluate(
                $kind,
                $row['baseline'],
                $row['threshold'],
                $offer->price ?? '0',
                $offer->salable
            );
            if ($reason !== 'ready') {
                return $decisions[$key] = $reason;
            }
            $limits = $this->budget->limits($store, $offer, $email);
            [$url, $tracking] = $this->links->product($offer, $row, $email);
            $receipt = bin2hex(random_bytes(32));
            $variables = [
                'product_label' => $offer->label, 'condition' => $this->message->condition($row),
                'price' => $kind === 'stock' ? '' : $offer->formattedPrice(),
                'product_url' => $url, 'cancel_url' => $this->message->url('cancel', $receipt),
            ];
        } catch (\InvalidArgumentException | NoSuchEntityException) {
            return $decisions[$key] = 'selection_unavailable';
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }

        try {
            $transport = $this->mailer->prepare('notification', $store, $email, $variables);
        } catch (\Throwable $e) {
            $this->ledger->preparationFailed($row);
            $this->failure('Unable to prepare a product alert.', $row, $e);
            return null;
        }
        $claim = $this->ledger->acquire($row, $limits, $tracking);
        if ($claim === 'stock_budget') {
            return $decisions[$key] = $claim;
        }
        if ($claim !== 'acquired') {
            return $claim === 'stale' ? null : $claim;
        }
        try {
            $this->mailer->send($transport, $store, $this->ledger->intent($row));
        } catch (\Throwable $e) {
            $this->alerts->finish($id, null);
            $this->failure('Product alert delivery is uncertain.', $row, $e);
            return null;
        }
        $this->alerts->finish($id, $receipt);
        return null;
    }

    /**
     * Keep addresses, selections and message contents out of failure logs.
     *
     * @param string $message
     * @param array $row
     * @param \Throwable $e
     */
    private function failure(string $message, array $row, \Throwable $e): void
    {
        $this->logger->error($message, ['id' => (int)$row['alert_id'], 'type' => $e::class]);
    }
}
