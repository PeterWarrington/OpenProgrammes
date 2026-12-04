<?php
declare(strict_types = 1);

namespace App\Admin\Command;

use App\Admin\Denormalisation\Denormaliser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Doctrine\DBAL\Connection;
use Throwable;

/**
 * Recompute every denormalised column in the catalogue.
 *
 *     docker-compose exec -u www-data php bin/console admin:rebuild-denormalised
 *
 * Three jobs:
 *
 *  1. Fix a catalogue that was written without maintaining the denormalisation
 *     - an import, a hand-edited row, or the development fixture, every
 *     counter of which is zero. Zeroed counters do not look like an error:
 *     they look like an empty site, because /programmes orders by them and the
 *     programme nav decides which sections exist from them.
 *
 *  2. Recover after a crash halfway through a write.
 *
 *  3. PROVE the incremental path. Admin calls Denormaliser::refresh() after
 *     every write; this command computes the same values for every row in the
 *     table. If the incremental path is right, this changes NOTHING - and
 *     because the report counts rows whose stored value actually differed, a
 *     total of 0 is that proof. Run it after a session of editing; if it
 *     reports changes, Admin has a hole in it and the step names say where.
 *
 * `--check` makes it report without writing, by running inside a transaction
 * that is rolled back - useful in a cron or a smoke test that wants to assert
 * the catalogue is self-consistent without touching it.
 */
class RebuildDenormalisedCommand extends Command
{
    /** @var Denormaliser */
    private $denormaliser;

    /** @var Connection */
    private $connection;

    public function __construct(Denormaliser $denormaliser, Connection $connection)
    {
        parent::__construct();
        $this->denormaliser = $denormaliser;
        $this->connection = $connection;
    }

    protected function configure(): void
    {
        $this
            ->setName('admin:rebuild-denormalised')
            ->setDescription('Recompute the denormalised columns on core_entity and regenerate collapsed_broadcast')
            ->addOption(
                'check',
                null,
                InputOption::VALUE_NONE,
                'Compute everything, report it and roll back without writing. Exits 1 if anything is out of date.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $check = (bool) $input->getOption('check');

        $io->title($check
            ? 'Checking the denormalised schema'
            : 'Rebuilding the denormalised schema');

        $started = microtime(true);

        // --check computes everything and throws the writes away. Doing it in
        // a transaction rather than with a second "would this change?" code
        // path keeps one definition of each column; see Denormaliser.
        if ($check) {
            $this->connection->beginTransaction();
        }

        try {
            $report = $this->denormaliser->rebuild();
        } catch (Throwable $e) {
            if ($check && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $io->error($e->getMessage());

            return 1;
        }

        if ($check) {
            $this->connection->rollBack();
        }

        $rows = [];
        foreach ($report->getSteps() as $step => $changed) {
            $rows[] = [$step, $changed === 0 ? '-' : (string) $changed];
        }
        $io->table(['step', 'rows changed'], $rows);

        $io->writeln(sprintf(
            '%d core entities in scope, %d rows changed, %.2fs',
            $report->getEntitiesInScope(),
            $report->getTotalChanged(),
            microtime(true) - $started
        ));

        if ($report->isNoOp()) {
            $io->success('Nothing to do: every denormalised value already matched the primary data.');

            return 0;
        }

        if ($check) {
            $io->warning(sprintf(
                '%d rows are out of date. Nothing was written; run without --check to fix them.',
                $report->getTotalChanged()
            ));

            return 1;
        }

        $io->success(sprintf('Rebuilt. %d rows were out of date.', $report->getTotalChanged()));

        return 0;
    }
}
