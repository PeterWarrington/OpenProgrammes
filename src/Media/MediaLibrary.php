<?php
declare(strict_types = 1);

namespace App\Media;

use App\Media\Entity\Media;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\Entity\Version;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read access to uploaded media, for presenters and controllers.
 *
 * The one read-side entry point: it takes *domain* entities (what the vendor
 * services return) and hands back Media rows, so nothing outside src/Media
 * needs the entity manager or has to know that the table joins the data-side
 * Version. Lookups are memoised per request, because a page can ask for the
 * same file more than once while building a player and its download button.
 */
class MediaLibrary
{
    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var array<string, Media|null> */
    private $cache = [];

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    /**
     * The file to play for a programme item: the one attached to the Version
     * given, or - when the caller has no Version to hand - whichever of the
     * item's versions has a file.
     */
    public function findPlayable(ProgrammeItem $programmeItem, ?Version $version = null): ?Media
    {
        if ($version !== null) {
            return $this->findForVersion($version);
        }

        return $this->remember('item:' . $programmeItem->getPid(), function () use ($programmeItem) {
            return $this->repository()->findOneByProgrammeItemPid((string) $programmeItem->getPid());
        });
    }

    public function findForVersion(Version $version): ?Media
    {
        return $this->remember('version:' . $version->getPid(), function () use ($version) {
            return $this->repository()->findOneByVersionPid((string) $version->getPid());
        });
    }

    /**
     * What a podcast <enclosure> points at.
     */
    public function findDownloadableForVersion(Version $version): ?Media
    {
        return $this->remember('download:' . $version->getPid(), function () use ($version) {
            return $this->repository()->findDownloadableByVersionPid((string) $version->getPid());
        });
    }

    /**
     * The downloadable files for a page of versions in one query, keyed by
     * version pid. Primes the per-request cache, so a later
     * findDownloadableForVersion() for any of them costs nothing.
     *
     * @param Version[] $versions
     * @return Media[] version pid => Media
     */
    public function findDownloadableForVersions(array $versions): array
    {
        $pids = [];
        foreach ($versions as $version) {
            $pids[] = (string) $version->getPid();
        }
        $pids = array_values(array_unique($pids));

        $found = $this->repository()->findDownloadableByVersionPids($pids);
        foreach ($pids as $pid) {
            $this->cache['download:' . $pid] = $found[$pid] ?? null;
        }

        return $found;
    }

    /**
     * An uploaded image, by the filename the image presenters address it
     * under - the last segment of /images/ic/{recipe}/{filename}.
     */
    public function findImageByFilename(string $filename): ?Media
    {
        return $this->remember('image:' . $filename, function () use ($filename) {
            return $this->repository()->findImageByFilename($filename);
        });
    }

    /**
     * An uploaded image by its PID, whatever extension it was stored with.
     *
     * The fallback for an address built by a caller that had only a pid and
     * had to assume an extension. See
     * App\Media\MediaRepository::findImageByPid() for why that happens and
     * why the extension is advisory.
     */
    public function findImageByPid(string $pid): ?Media
    {
        return $this->remember('imagepid:' . $pid, function () use ($pid) {
            return $this->repository()->findImageByPid($pid);
        });
    }

    public function repository(): MediaRepository
    {
        /** @var MediaRepository $repository */
        $repository = $this->entityManager->getRepository(Media::class);

        return $repository;
    }

    private function remember(string $key, callable $load): ?Media
    {
        if (!array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $load();
        }

        return $this->cache[$key];
    }
}
