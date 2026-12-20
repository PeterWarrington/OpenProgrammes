<?php
declare(strict_types = 1);

namespace App\Media;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A picture for a programme that has none, taken from its latest clip.
 *
 * Pictures inherit DOWNWARDS (an episode with no image shows its brand's),
 * so a brand made in the admin with no picture leaves every page of it, and
 * every tile and promotion of it, with a blank. Its clips usually do have one,
 * because App\Media\MediaUploader makes a still from each upload.
 *
 * Two ways in, one rule:
 *
 *   lendToAncestors()  when a clip gets a picture, every ancestor (series,
 *                      brand) with NO picture of its own takes it. The clip
 *                      that just got one is the latest clip.
 *   fillAll()          the backfill (`app:programmes:fill-images`): every
 *                      brand, series and episode with no picture takes the
 *                      picture of its newest clip that has one.
 *
 * A programme that HAS a picture is never touched, so an editor's choice is
 * never replaced - and the picture is the programme's own once given, so a
 * later clip does not replace it either. An editor changes it like any other.
 */
class ProgrammeImageFallback
{
    /** @var EntityManagerInterface */
    private $entityManager;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    /**
     * Give $item's picture to each ancestor with none. Does not flush.
     *
     * @return CoreEntity[] the ancestors that took it
     */
    public function lendToAncestors(CoreEntity $item): array
    {
        $image = $item->getImage();
        if (!$item instanceof Clip || $image === null) {
            return [];
        }

        $given = [];
        // Bounded: a parent chain is a handful deep, and a cycle (which the
        // admin refuses, but data is data) must not hang an upload.
        for ($parent = $item->getParent(), $depth = 0; $parent !== null && $depth < 16; $parent = $parent->getParent(), $depth++) {
            if ($parent->getImage() === null) {
                $parent->setImage($image);
                $given[] = $parent;
            }
        }

        return $given;
    }

    /**
     * Every programme with no picture whose descendants include a clip with
     * one: [programme pid, image pid] of the NEWEST such clip.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function candidates(): array
    {
        /** @var Connection $db */
        $db = $this->entityManager->getConnection();

        $rows = $db->fetchAll(
            'SELECT p.pid AS programme_pid, ('
            . ' SELECT i.pid FROM core_entity c INNER JOIN image i ON i.id = c.image_id'
            . "  WHERE c.type = 'clip' AND c.is_embargoed = 0 AND i.is_embargoed = 0"
            . "  AND (c.ancestry LIKE CONCAT(p.id, ',%') OR c.ancestry LIKE CONCAT('%,', p.id, ',%'))"
            . '  AND c.id <> p.id'
            . '  ORDER BY COALESCE(c.release_date, c.streamable_from, c.created_at) DESC, c.id DESC LIMIT 1'
            . ' ) AS image_pid'
            . ' FROM core_entity p'
            . " WHERE p.type IN ('brand', 'series', 'episode') AND p.image_id IS NULL"
            . ' ORDER BY p.id'
        );

        $out = [];
        foreach ($rows as $row) {
            if (!empty($row['image_pid'])) {
                $out[] = [(string) $row['programme_pid'], (string) $row['image_pid']];
            }
        }

        return $out;
    }

    /**
     * Apply candidates(). Flushes.
     *
     * @return array<int, array{0: string, 1: string}> what was done
     */
    public function fillAll(): array
    {
        $done = [];
        $entities = $this->entityManager->getRepository(CoreEntity::class);
        $images = $this->entityManager->getRepository(Image::class);

        foreach ($this->candidates() as [$programmePid, $imagePid]) {
            $programme = $entities->findOneBy(['pid' => $programmePid]);
            $image = $images->findOneBy(['pid' => $imagePid]);
            if ($programme instanceof CoreEntity && $image instanceof Image && $programme->getImage() === null) {
                $programme->setImage($image);
                $done[] = [$programmePid, $imagePid];
            }
        }

        $this->entityManager->flush();

        return $done;
    }
}
