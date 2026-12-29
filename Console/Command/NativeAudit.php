<?php
declare(strict_types=1);

namespace KramKit\ProductAlerts\Console\Command;

use KramKit\ProductAlerts\Model\Operations\NativeAudit as Report;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class NativeAudit extends Command
{
    /**
     * @param Report $report
     */
    public function __construct(private readonly Report $report)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:product-alerts:migration:audit')
            ->setDescription('Dry-run audit of Magento native alert subscriptions and provider overlap')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Write the report as JSON');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = $this->report->report();
        if ($input->getOption('json')) {
            $output->writeln(
                json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                OutputInterface::OUTPUT_RAW
            );
            return Command::SUCCESS;
        }

        $io = new SymfonyStyle($input, $output);
        $io->table(
            ['Website', 'Channel', 'Native subscriptions', 'Native history', 'Unmapped store',
                'Default store ID', 'Native enabled store IDs', 'KramKit configured store IDs'],
            array_map(static fn(array $row): array => [
                $row['website_code'], $row['channel'], $row['native_queue'],
                $row['native_history'], $row['unmapped_store'], $row['default_store_id'],
                implode(', ', $row['native_enabled_stores']), implode(', ', $row['kramkit_enabled_stores']),
            ], $rows)
        );
        $io->note('This dry run leaves both providers and all subscriptions unchanged. '
            . 'Shopper confirmation is required for a new KramKit request.');
        return Command::SUCCESS;
    }
}
