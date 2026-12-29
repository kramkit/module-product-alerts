<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Console\Command;

use InvalidArgumentException;
use KramKit\ProductAlerts\Model\Operations\NativeAudit;
use Magento\Framework\Exception\NoSuchEntityException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class NativeCutoverCheck extends Command
{
    /**
     * @param NativeAudit $report
     */
    public function __construct(private readonly NativeAudit $report)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:product-alerts:migration:check-cutover')
            ->setDescription('Check a website channel before enabling KramKit delivery')
            ->addArgument('website-id', InputArgument::REQUIRED, 'Storefront website ID')
            ->addArgument('channel', InputArgument::REQUIRED, 'stock or price')
            ->addOption(
                'confirm-native-drained',
                null,
                InputOption::VALUE_NONE,
                'Confirm the Magento product_alert queue and in-flight native jobs have drained'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $website = (string)$input->getArgument('website-id');
        if (!ctype_digit($website) || (int)$website < 1 || (int)$website > 65535) {
            $io->error('Enter a valid storefront website ID.');
            return Command::INVALID;
        }
        try {
            [$row] = $this->report->report((int)$website, (string)$input->getArgument('channel'));
        } catch (InvalidArgumentException | NoSuchEntityException) {
            $io->error('Choose an existing storefront website ID and the stock or price channel.');
            return Command::INVALID;
        }

        $blockers = [];
        if ($row['native_enabled_stores']) {
            $blockers[] = 'Disable native alerts for this channel in all website store views,'
                . ' including inherited settings.';
        }
        if ($row['kramkit_enabled_stores']) {
            $blockers[] = 'Keep KramKit alerts disabled for this channel until the cutover check passes.';
        }
        if (!$input->getOption('confirm-native-drained')) {
            $blockers[] = 'Verify the native queue and in-flight jobs are drained, then pass --confirm-native-drained.';
        }
        if ($row['default_store_id'] === 0) {
            $blockers[] = 'Configure a default store view for the storefront website.';
        }
        if ($blockers) {
            $io->error($blockers);
            return Command::FAILURE;
        }

        $io->success('Configuration checks passed and native queue drainage was confirmed by the operator.');
        $io->note('You can now enable the KramKit channel. The audit preserves all native subscriptions. '
            . 'Shoppers must request and confirm new KramKit alerts.');
        return Command::SUCCESS;
    }
}
