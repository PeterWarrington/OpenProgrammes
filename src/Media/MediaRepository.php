<?php
declare(strict_types = 1);

namespace App\Media;

use App\Media\Entity\Media;
use Doctrine\ORM\EntityRepository;

/**
 * Queries for the `media` table.
 *
 * Everything here is keyed by pid or by image filename rather than by a
 * database id, because the callers hold *domain* entities
 * (BBC\...\Domain\Entity\Version) while this table joins the *data* entities
 * (BBC\...\Data\ProgrammesDb\Entity\Version). A pid is the only identifier
 * both sides agree on, and looking up by pid also avoids touching an
 * association the vendor service may not have fetched.
 */
class MediaRepository extends EntityRepository
{
    /**
     * The file to play for a Version.
     */
    public function findOneByVersionPid(string $versionPid): ?Media
    {
        return $this->createQueryBuilder('media')
            ->join('media.version', 'version')
            ->andWhere('version.pid = :pid')
            ->andWhere('media.kind IN (:kinds)')
            ->setParameter('pid', $versionPid)
            ->setParameter('kinds', [MediaKind::AUDIO, MediaKind::VIDEO])
            ->orderBy('media.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The file to play for a ProgrammeItem, found through whichever of its
     * versions has one. Preferring the item's own streamable version would
     * mean reading an association that is often unfetched, so this goes by
     * the item's pid and takes the oldest attached file.
     */
    public function findOneByProgrammeItemPid(string $programmeItemPid): ?Media
    {
        return $this->createQueryBuilder('media')
            ->join('media.version', 'version')
            ->join('version.programmeItem', 'programmeItem')
            ->andWhere('programmeItem.pid = :pid')
            ->andWhere('media.kind IN (:kinds)')
            ->setParameter('pid', $programmeItemPid)
            ->setParameter('kinds', [MediaKind::AUDIO, MediaKind::VIDEO])
            ->orderBy('media.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The downloadable file for a Version - what a podcast <enclosure> points
     * at.
     */
    public function findDownloadableByVersionPid(string $versionPid): ?Media
    {
        return $this->createQueryBuilder('media')
            ->join('media.version', 'version')
            ->andWhere('version.pid = :pid')
            ->andWhere('media.isDownloadable = true')
            ->setParameter('pid', $versionPid)
            ->orderBy('media.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The downloadable files for several Versions at once, keyed by version
     * pid. The podcast page and feed both render a page of episodes, so this
     * is what keeps them to one query instead of one per episode.
     *
     * @param string[] $versionPids
     * @return Media[] version pid => Media
     */
    public function findDownloadableByVersionPids(array $versionPids): array
    {
        if (empty($versionPids)) {
            return [];
        }

        $rows = $this->createQueryBuilder('media')
            ->select('media', 'version.pid AS versionPid')
            ->join('media.version', 'version')
            ->andWhere('version.pid IN (:pids)')
            ->andWhere('media.isDownloadable = true')
            ->setParameter('pids', $versionPids)
            ->orderBy('media.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byPid = [];
        foreach ($rows as $row) {
            $pid = $row['versionPid'];
            if (!isset($byPid[$pid])) {
                $byPid[$pid] = $row[0];
            }
        }

        return $byPid;
    }

    /**
     * An image by the filename it is addressed under, i.e. the last segment of
     * /images/ic/{recipe}/{filename}.
     */
    public function findImageByFilename(string $filename): ?Media
    {
        return $this->findOneBy(['imageFilename' => $filename, 'kind' => MediaKind::IMAGE]);
    }

    /**
     * An image by its PID, whatever extension it was stored with.
     *
     * ===================== WHY THE EXTENSION CANNOT BE TRUSTED ===========
     *
     * `image_filename` is `{pid}.{ext}`, and most callers know both. Some
     * know only the pid: a content block stores a pid, a promotion's picture
     * is a pid, and `App\DsShared\Utilities\Image\ImagePresenter` is
     * CONSTRUCTED with a pid string and no services, so all three built the
     * address by appending `.jpg`.
     *
     * The effect was that a PNG rendered correctly on a programme page -
     * where `ImageEntityPresenter` asks the `Image` entity for its own URL
     * and so knows the extension - and as a flat placeholder everywhere a
     * pid is all there is.
     *
     * The presenter cannot be fixed in place (a presenter that queried the
     * database to resolve a filename would be a presenter doing I/O), and the
     * extension is not part of the picture's IDENTITY in any case: the pid
     * is, there is nothing resampling or converting anything
     * (App\Controller\ImageController serves the original bytes for every
     * recipe), and `/images/ic/{recipe}/{filename}` is a shape kept for
     * compatibility rather than a content type negotiation.
     *
     * So this is the fallback the controller uses when the exact filename is
     * not stored, and the extension in the URL becomes advisory. An exact
     * filename match still wins, so nothing that was already right changes.
     */
    public function findImageByPid(string $pid): ?Media
    {
        if ($pid === '') {
            return null;
        }

        return $this->createQueryBuilder('media')
            ->andWhere('media.kind = :kind')
            ->andWhere('media.imageFilename LIKE :prefix')
            ->setParameter('kind', MediaKind::IMAGE)
            ->setParameter('prefix', $pid . '.%')
            ->orderBy('media.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Every file attached to a Version, for the admin UI.
     *
     * @return Media[]
     */
    public function findAllByVersionPid(string $versionPid): array
    {
        return $this->createQueryBuilder('media')
            ->join('media.version', 'version')
            ->andWhere('version.pid = :pid')
            ->setParameter('pid', $versionPid)
            ->orderBy('media.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Whether any other row points at the same stored file. Content-addressed
     * storage means two rows can share one file, so this is what makes
     * deleting a Media row safe.
     */
    public function countByPath(string $path): int
    {
        return (int) $this->createQueryBuilder('media')
            ->select('COUNT(media.id)')
            ->andWhere('media.path = :path')
            ->setParameter('path', $path)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
