<?php
declare(strict_types = 1);

namespace App\Seed\Command;

use App\Admin\Denormalisation\Denormaliser;
use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Seed\CataloguePurger;
use App\Seed\CatalogueSeeder;
use App\Seed\EditorialSeeder;
use App\Seed\MediaSeeder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * bin/console app:seed:catalogue
 *
 * Replace the catalogue with WHAT A FRESH INSTALLATION COMES UP WITH: three
 * channels - "TV", "Radio" and "Podcast" - and nothing else. No programmes,
 * no schedules, no pages, no media.
 *
 * That is the whole of the default, and it is the product decision. Somebody
 * installs this to publish their own catalogue; an invented broadcaster with
 * a market-town drama in it is something they have to delete first. Three
 * channels is the smallest thing that is still a working site, because a
 * programme cannot be created without a channel to commission it - and
 * "Podcast" is there so that somebody publishing a podcast is never asked
 * which television or radio station it is on.
 *
 * ================================== --demo =================================
 *
 * `app:seed:catalogue --demo` ADDS a small example: one TV programme with a
 * series, three episodes and a clip, one radio programme with an episode and
 * a clip, a gallery, a collection, a featured item, some credits, a week of
 * schedules, one example feature, four example profiles and two generated
 * media files.
 *
 * It exists for two consumers and no others:
 *
 *   * the component styleguide under /programmes/styleguide/ds2013, which
 *     renders real components from real rows and therefore hardcodes pids;
 *   * local/bin/wysiwyg-structural-identity.sh and
 *     local/bin/document-round-trip.sh, which compare the editing render of a
 *     page against its published render and so need a page with something on
 *     it.
 *
 * Neither is a user's problem, so neither is in the default. Every name in it
 * is what the thing is - "A Programme", "Series 1", "Episode 1" - rather than
 * invented flavour.
 *
 * ========================= IT IS ONE COMMAND ON PURPOSE ===================
 *
 * Seeding used to be three steps that had to be remembered in order - load the
 * fixture, attach media by hand, rebuild the denormalised columns - and the
 * site was subtly wrong after any two of them. It is one command because the
 * steps are not optional:
 *
 *   1. PURGE      a seed that added to what was there would collide on pids
 *   2. CATALOGUE  the channels, and with --demo the programmes too
 *   3. PAGES      --demo only: the feature and the profiles, through Admin's
 *                 own writer
 *   4. MEDIA      --demo only: the two sample files, through
 *                 App\Media\MediaUploader, which is what makes anything
 *                 playable
 *   5. REBUILD    every counter, every `ancestry`, and `collapsed_broadcast`,
 *                 which is wholly derived and which no schedule page can be
 *                 rendered without
 *
 * Step 5 is also a TEST of the write side: the seed deliberately writes no
 * denormalised value at all, so the rebuild has to compute every one of them
 * from the primary data. `admin:rebuild-denormalised --check` straight
 * afterwards should report nothing to do, and this command says so. It runs
 * in both modes: on an empty catalogue it has nothing to do, which is itself
 * worth knowing.
 */
class SeedCatalogueCommand extends Command
{
    protected static $defaultName = 'app:seed:catalogue';

    /** @var CataloguePurger */
    private $purger;

    /** @var CatalogueSeeder */
    private $catalogue;

    /** @var EditorialSeeder */
    private $editorial;

    /** @var MediaSeeder */
    private $media;

    /** @var Denormaliser */
    private $denormaliser;

    /** @var ProgrammeCacheReset */
    private $cacheReset;

    public function __construct(
        CataloguePurger $purger,
        CatalogueSeeder $catalogue,
        EditorialSeeder $editorial,
        MediaSeeder $media,
        Denormaliser $denormaliser,
        ProgrammeCacheReset $cacheReset
    ) {
        parent::__construct();
        $this->purger = $purger;
        $this->catalogue = $catalogue;
        $this->editorial = $editorial;
        $this->media = $media;
        $this->denormaliser = $denormaliser;
        $this->cacheReset = $cacheReset;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Replace the catalogue with the three default channels and nothing else - no programmes (purges first)')
            ->addOption('demo', null, InputOption::VALUE_NONE, 'Also seed the example programmes, pages and media the styleguide and the verification scripts need')
            ->addOption('no-media', null, InputOption::VALUE_NONE, 'With --demo: skip the sample audio and video; nothing will be playable')
            ->addOption('no-pages', null, InputOption::VALUE_NONE, 'With --demo: skip the example feature and profiles')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask before deleting what is there');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $demo = (bool) $input->getOption('demo');
        $io->title($demo ? 'Seeding the channels and the example content' : 'Seeding the channels');

        if (!$demo) {
            $io->text([
                'The default seed is THREE CHANNELS AND NO PROGRAMMES: "TV", "Radio" and',
                '"Podcast", which is the default one. That is what a fresh installation comes',
                'up with, and the catalogue is then yours to fill in from /admin.',
                '',
                'Pass --demo to also seed the example programmes the component styleguide and the',
                'verification scripts need.',
            ]);
        }

        $io->warning('This DELETES every programme, schedule, page and uploaded file in this database.');
        if (!$input->getOption('force') && $input->isInteractive()) {
            if (!$io->confirm('Carry on?', false)) {
                $io->text('Nothing was changed.');

                return 0;
            }
        }

        try {
            $io->section('1. Purging');
            $io->text(sprintf('%d tables emptied.', $this->purger->purge()));

            $io->section('2. The catalogue');
            $this->report($io, $this->catalogue->seed($demo));

            $io->section('3. Pages');
            if (!$demo) {
                $io->text('None. The example feature and profiles are --demo only.');
            } elseif ($input->getOption('no-pages')) {
                $io->text('Skipped (--no-pages).');
            } else {
                $this->report($io, $this->editorial->seed());
            }

            $io->section('4. Media');
            if (!$demo) {
                $io->text([
                    'None. There are no programmes to attach a file to, and no pictures are',
                    'attached in either mode - an image row with no file is served as a flat',
                    'placeholder, which is a better holding image than a generated swatch.',
                ]);
            } elseif ($input->getOption('no-media')) {
                $io->text('Skipped (--no-media). Nothing in the catalogue will be playable.');
            } else {
                $this->report($io, $this->media->seed(
                    $this->catalogue->mediaPlan(),
                    $this->catalogue->firstBroadcastDates()
                ));
            }

            // Everything above writes primary data only. This is where the
            // counters, the ancestry and collapsed_broadcast come from.
            $io->section('5. Rebuilding the denormalised columns');
            $report = $this->denormaliser->rebuild();
            $lines = [];
            foreach ($report->getSteps() as $step => $changed) {
                $lines[] = sprintf('%6d  %s', $changed, $step);
            }
            $io->text($lines);
            $io->text(sprintf(
                '%d core entities in scope, %d rows written.',
                $report->getEntitiesInScope(),
                $report->getTotalChanged()
            ));
            // ===================== AND THE READ CACHE =====================
            //
            // `cache.programmes` is a SEPARATE POOL and `cache:clear` does
            // not empty it: it keeps mapped domain objects for 120 seconds,
            // keyed by query. After a purge-and-reseed every one of those
            // keys answers for rows that no longer exist, so for two minutes
            // the site serves the catalogue it had before - which has already
            // cost one wave a false diagnosis ("the episode is in the feed
            // and not on the page") and is half of the reason a freshly
            // seeded install looks broken.
            //
            // Last, because it has to happen after the writes rather than
            // before them. See App\Admin\Wysiwyg\ProgrammeCacheReset for
            // why the whole pool goes.
            $io->section('6. Forgetting the cached catalogue');
            $this->cacheReset->clear();
            $io->text([
                'cache.programmes emptied. It is a separate pool from the one `cache:clear`',
                'empties, and it holds mapped programmes for 120 seconds.',
            ]);
        } catch (Throwable $e) {
            $io->error($e->getMessage());
            if ($output->isVerbose()) {
                $io->text($e->getTraceAsString());
            }

            return 1;
        }

        $io->success($demo ? 'Seeded, with the example content.' : 'Seeded: three channels, no programmes.');
        $io->text([
            'Check it with:',
            '    bin/console admin:rebuild-denormalised --check     (should report nothing to do)',
        ]);
        if ($demo) {
            $io->text('Then look at /programmes, /schedules, /programmes/styleguide/ds2013 and /admin.');
        } else {
            $io->text([
                'Then go to /admin and make something. The quickest route is the',
                '"Add a podcast episode" button on the dashboard, which creates the show, the',
                'episode and the feed in one step.',
            ]);
        }

        return 0;
    }

    /**
     * @param int[] $counts
     */
    private function report(SymfonyStyle $io, array $counts): void
    {
        $lines = [];
        foreach ($counts as $what => $count) {
            if ($count > 0) {
                $lines[] = sprintf('%6d  %s', $count, $what);
            }
        }
        $io->text($lines ?: ['nothing']);
    }
}
