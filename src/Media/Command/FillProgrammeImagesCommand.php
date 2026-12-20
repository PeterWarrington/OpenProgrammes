<?php
declare(strict_types = 1);

namespace App\Media\Command;

use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Media\ProgrammeImageFallback;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Give every brand, series and episode with no picture the picture of its
 * newest clip. New uploads do this as they happen (App\Media\MediaUploader);
 * this is for what was there before. See App\Media\ProgrammeImageFallback.
 */
class FillProgrammeImagesCommand extends Command
{
    protected static $defaultName = 'app:programmes:fill-images';

    /** @var ProgrammeImageFallback */
    private $fallback;

    /** @var ProgrammeCacheReset */
    private $cacheReset;

    public function __construct(ProgrammeImageFallback $fallback, ProgrammeCacheReset $cacheReset)
    {
        parent::__construct();
        $this->fallback = $fallback;
        $this->cacheReset = $cacheReset;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Give programmes with no picture the picture of their newest clip')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List what would change, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rows = $input->getOption('dry-run') ? $this->fallback->candidates() : $this->fallback->fillAll();

        if ($rows === []) {
            $io->success('Every programme with a clip picture to borrow already has a picture.');

            return 0;
        }

        $io->table(['Programme', 'Picture'], $rows);

        if ($input->getOption('dry-run')) {
            $io->note(count($rows) . ' programmes would be given a picture. Nothing was changed.');

            return 0;
        }

        $this->cacheReset->clear();
        $io->success(count($rows) . ' programmes were given a picture.');

        return 0;
    }
}
