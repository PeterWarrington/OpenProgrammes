<?php
declare(strict_types = 1);

namespace App\Media\Command;

use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Media\Exception\MediaException;
use App\Media\MediaUploader;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use SplFileInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Attach a media file from the command line.
 *
 *   bin/console app:media:add <file> --for-version=<version pid> [--duration=1800]
 *   bin/console app:media:add <file> --for-image=<image pid>
 *
 * The same App\Media\MediaUploader the admin UI calls, so this is both a
 * useful way to seed a local database or run a bulk import and the cheapest
 * way to check the upload path end to end without a browser.
 */
class AddMediaCommand extends Command
{
    protected static $defaultName = 'app:media:add';

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var MediaUploader */
    private $uploader;

    /** @var ProgrammeCacheReset */
    private $cacheReset;

    public function __construct(
        EntityManagerInterface $entityManager,
        MediaUploader $uploader,
        ProgrammeCacheReset $cacheReset
    ) {
        parent::__construct();
        $this->cacheReset = $cacheReset;
        $this->entityManager = $entityManager;
        $this->uploader = $uploader;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Attach an uploaded media file to a version or an image')
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the file to store')
            // Not --version / --image: Symfony's own --version is global.
            ->addOption('for-version', null, InputOption::VALUE_REQUIRED, 'Pid of the Version to attach audio or video to')
            ->addOption('for-image', null, InputOption::VALUE_REQUIRED, 'Pid of the Image to attach an image file to')
            ->addOption('duration', null, InputOption::VALUE_REQUIRED, 'Duration in seconds (there is no media probe here)')
            ->addOption('not-streamable', null, InputOption::VALUE_NONE, 'Store the file without making the programme playable')
            ->addOption('no-download', null, InputOption::VALUE_NONE, 'Do not offer the file as a download / podcast enclosure')
            ->addOption('download', null, InputOption::VALUE_NONE, 'Offer the file as a download even if it is video')
            ->addOption('available-from', null, InputOption::VALUE_REQUIRED, 'Availability start, any strtotime string')
            ->addOption('available-until', null, InputOption::VALUE_REQUIRED, 'Availability end, any strtotime string');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $path = (string) $input->getArgument('file');
        if (!is_file($path)) {
            $io->error(sprintf('No such file: %s', $path));
            return 1;
        }
        $file = new SplFileInfo($path);

        $versionPid = $input->getOption('for-version');
        $imagePid = $input->getOption('for-image');

        if (($versionPid === null) === ($imagePid === null)) {
            $io->error('Give exactly one of --for-version=<pid> or --for-image=<pid>.');
            return 1;
        }

        try {
            if ($imagePid !== null) {
                $media = $this->attachImage($io, (string) $imagePid, $file);
            } else {
                $media = $this->attachVersion($io, $input, (string) $versionPid, $file);
            }
        } catch (MediaException $e) {
            $io->error($e->getMessage());
            return 1;
        }

        if ($media === null) {
            return 1;
        }

        // FORGET WHAT THE SITE KNEW ABOUT THE PROGRAMMES.
        //
        // `cache.programmes` keeps mapped domain objects for 120 seconds, so
        // without this a file attached here is invisible for up to two
        // minutes: the episode is downloadable, the RSS feed (which is built
        // from a different query) carries it immediately, and the HTML
        // downloads page does not. That looks exactly like "my episode did
        // not appear", and it cost a diagnosis.
        //
        // Every write from the editing surface already ends in this call
        // (App\Admin\Controller\Api\CatalogueApiController); a write from
        // the command line is no different.
        $this->cacheReset->clear();

        $io->success(sprintf(
            'Stored %s (%s, %d bytes) as media #%d at %s',
            $media->getOriginalFilename(),
            $media->getMimeType(),
            $media->getByteSize(),
            $media->getId(),
            $media->getPath()
        ));

        return 0;
    }

    private function attachImage(SymfonyStyle $io, string $pid, SplFileInfo $file)
    {
        $image = $this->entityManager->getRepository(Image::class)->findOneBy(['pid' => $pid]);
        if ($image === null) {
            $io->error(sprintf('No image with pid "%s".', $pid));
            return null;
        }

        return $this->uploader->attachToImage($image, $file);
    }

    private function attachVersion(SymfonyStyle $io, InputInterface $input, string $pid, SplFileInfo $file)
    {
        $version = $this->entityManager->getRepository(Version::class)->findOneBy(['pid' => $pid]);
        if ($version === null) {
            $io->error(sprintf('No version with pid "%s".', $pid));
            return null;
        }

        $options = [
            'streamable' => !$input->getOption('not-streamable'),
        ];
        if ($input->getOption('duration') !== null) {
            $options['duration'] = (int) $input->getOption('duration');
        }
        if ($input->getOption('no-download')) {
            $options['downloadable'] = false;
        } elseif ($input->getOption('download')) {
            $options['downloadable'] = true;
        }
        foreach (['available-from' => 'available_from', 'available-until' => 'available_until'] as $option => $key) {
            if ($input->getOption($option) !== null) {
                $options[$key] = new DateTime((string) $input->getOption($option));
            }
        }

        return $this->uploader->attachToVersion($version, $file, $options);
    }
}
