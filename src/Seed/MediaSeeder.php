<?php
declare(strict_types = 1);

namespace App\Seed;

use App\Media\Exception\MediaException;
use App\Media\MediaUploader;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use SplFileInfo;

/**
 * The two sample files, attached through App\Media\MediaUploader - the same
 * call the admin UI makes.
 *
 * ONLY RUN BY `app:seed:catalogue --demo`. The default seed has no programmes,
 * so there is nothing to attach a file to and nothing is attached.
 *
 * ========================= WHY THERE ARE ONLY TWO =========================
 *
 * One tone and one slate, and that is the whole of it. They exist because the
 * component styleguide has pages about the PLAY button - what it says for
 * audio, for video, for an audio programme on a television channel - and a
 * play button is only honest about something that is actually playable.
 * `streamable` means "there is a file", so demonstrating the player needs a
 * file.
 *
 * The store is CONTENT-ADDRESSED - the stored name is the SHA-256 of the
 * bytes - so attaching the same tone to four versions costs one copy on disk.
 *
 * ===================== THE FILES ARE SYNTHESISED, NOT CLIPS ================
 *
 * `seeds/media/` holds nothing anybody owns and nothing that is content:
 * `sample-audio-tone.mp3` is a generated sine tone and
 * `sample-video-slate.mp4` is a blank slate with a moving marker, both made
 * with ffmpeg (the command lines are in local/README.md). Neither is meant to
 * be listened to or watched.
 *
 * ========================= AND NO PICTURES AT ALL =========================
 *
 * There were four generated JPEGs here. They are gone. An `image` row with no
 * file is served as a flat placeholder at whatever recipe is asked for by
 * App\Controller\ImageController, which is a better holding image than a
 * generated colour swatch and means this repository ships no sample pictures
 * for anybody to mistake for content. `attachToImage()` is still on the
 * uploader and is what the admin's picture library calls; nothing in the seed
 * calls it.
 *
 * ===================== WHAT THE UPLOADER DOES THAT THIS DOES NOT ===========
 *
 * MediaUploader maintains every denormalised flag the pages-service read
 * queries select on - `streamable`, `streamable_from`, `streamable_until`,
 * `streamable_version_id`, `downloadable_version_id`,
 * `downloadable_media_sets`, `media_type`, `duration` - on BOTH the Version
 * and its ProgrammeItem. That is why App\Seed\CatalogueSeeder sets none of
 * them: availability means "there is a file", and this is where files arrive.
 *
 * What it CANNOT know about is ancestors. A brand's
 * `available_episodes_count` is a count over its descendants, and the uploader
 * only ever touches the item it was given. So the seed command runs
 * `App\Admin\Denormalisation\Denormaliser::rebuild()` after this, and
 * `admin:rebuild-denormalised --check` afterwards is what proves it worked.
 */
class MediaSeeder
{
    /** Relative to the project root. */
    public const DIRECTORY = 'seeds/media';

    private const AUDIO_FILE = 'sample-audio-tone.mp3';
    private const VIDEO_FILE = 'sample-video-slate.mp4';

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var MediaUploader */
    private $uploader;

    /** @var string */
    private $projectDir;

    public function __construct(
        EntityManagerInterface $entityManager,
        MediaUploader $uploader,
        string $projectDir
    ) {
        $this->entityManager = $entityManager;
        $this->uploader = $uploader;
        $this->projectDir = rtrim($projectDir, '/');
    }

    public function directory(): string
    {
        return $this->projectDir . '/' . self::DIRECTORY;
    }

    /**
     * Whether the sample files are present. They are generated rather than
     * committed-by-necessity, so a checkout may not have them, and a seed
     * without media is a usable catalogue - just one where nothing plays.
     */
    public function isAvailable(): bool
    {
        foreach ([self::AUDIO_FILE, self::VIDEO_FILE] as $file) {
            if (!is_file($this->directory() . '/' . $file)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, string>            $plan       programme pid => 'audio'|'video'
     * @param array<string, \DateTimeImmutable> $availableFrom programme pid => date
     * @return int[] counts, for the command's report
     */
    public function seed(array $plan, array $availableFrom): array
    {
        if (!$plan) {
            return ['audio files' => 0, 'video files' => 0, 'skipped' => 0];
        }

        if (!$this->isAvailable()) {
            throw new RuntimeException(sprintf(
                'The sample media in %s is missing. See "Seed data" in local/README.md for the '
                . 'ffmpeg lines that generate it, or pass --no-media.',
                self::DIRECTORY
            ));
        }

        $counts = ['audio files' => 0, 'video files' => 0, 'skipped' => 0];

        foreach ($plan as $pid => $kind) {
            $version = $this->version('p4' . substr($pid, -6));
            if ($version === null) {
                $counts['skipped']++;
                continue;
            }

            if ($kind === 'audio') {
                $file = self::AUDIO_FILE;
                $counts['audio files']++;
            } else {
                $file = self::VIDEO_FILE;
                $counts['video files']++;
            }

            $options = [
                // One flush at the end instead of one per file: thirty
                // flushes of a unit of work this size is most of the seed's
                // runtime.
                'flush' => false,
            ];
            if (isset($availableFrom[$pid])) {
                $options['available_from'] = new \DateTime($availableFrom[$pid]->format('Y-m-d H:i:s'));
            }

            try {
                $this->uploader->attachToVersion($version, new SplFileInfo($this->path($file)), $options);
            } catch (MediaException $e) {
                throw new RuntimeException(sprintf('Attaching %s to %s: %s', $file, $pid, $e->getMessage()), 0, $e);
            }
        }

        $this->entityManager->flush();

        return $counts;
    }

    private function path(string $file): string
    {
        return $this->directory() . '/' . $file;
    }

    private function version(string $pid): ?Version
    {
        return $this->entityManager->getRepository(Version::class)->findOneBy(['pid' => $pid]);
    }

}
