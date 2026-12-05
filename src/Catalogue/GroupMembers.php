<?php
declare(strict_types = 1);

namespace App\Catalogue;

use BBC\ProgrammesPagesService\Domain\Entity\Group;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use Doctrine\DBAL\Connection;

/**
 * WHAT IS INSIDE A COLLECTION OR A SEASON.
 *
 * ===================== WHY THIS HAD TO BE WRITTEN =========================
 *
 * `bbc/programmes-pages-service` can answer the question one way round and
 * not the other. `GroupsService::findByCoreEntityMembership()` takes a
 * programme and gives back the collections it is in - which is what the
 * "Featured in" box on an episode page is - and `ImagesService::findByGroup()`
 * takes a gallery and gives back its pictures. Nothing takes a group and
 * gives back the PROGRAMMES in it, because upstream never built the page that
 * would need it: a collection and a season both rendered
 * `find_by_pid/example_entity.html.twig`, the placeholder whose heading is
 * "It Lives!".
 *
 * The package is PINNED (see composer.json and the note in
 * AGENTS_README_PLAN.md), so adding a repository method is not available.
 * This is therefore one SQL statement in application code, which is the same
 * choice App\Catalogue\ServiceProgrammes already makes for "what is on a
 * channel" and App\Admin\Catalogue\CatalogueQueries makes for the admin.
 *
 * ===================== IT ANSWERS IN PIDS, DELIBERATELY ===================
 *
 * It returns Pids and not rows, and not half-built domain objects. The
 * controller hands them straight to
 * `CoreEntitiesService::findByPids($pids, 'Programme')`, which is a real
 * service method that hydrates the real domain entities - with their images,
 * master brands, networks and resolved ancestry - and which PRESERVES THE
 * ORDER OF THE PIDS IT WAS GIVEN (it says so in its own comment, and keys its
 * answer by pid). So the page gets proper `Programme` objects to hand to the
 * ordinary Ds2013 presenters, and there is no second idea anywhere of what a
 * programme card looks like.
 *
 * `'Programme'` and not `'CoreEntity'` is the filter that keeps that true: a
 * membership row can in principle point at another group, and a gallery is
 * not something `ds2013('programme', ...)` can render. The picker that adds
 * members is already scoped to episode, clip, series and brand
 * (`case 'member'` in App\Admin\Controller\Api\CatalogueApiController), so
 * this only matters for data that arrived some other way, and leaving such a
 * row out of the list is a better page than a 500.
 *
 * ===================== THE ORDER IS THE PANEL'S ORDER =====================
 *
 * `ORDER BY position IS NULL, position ASC, id ASC` - character for character
 * what `CatalogueQueries::membersFor()` uses. The editing panel and the
 * public page read the same table and MUST agree about which member is third,
 * or dragging one moves a different card than the one that was dragged.
 */
class GroupMembers
{
    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * The pids of a group's members, in the order the group puts them in.
     *
     * @return Pid[]
     */
    public function pidsOf(Group $group): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT e.pid FROM membership m'
            . ' INNER JOIN core_entity e ON e.id = m.member_core_entity_id'
            . ' WHERE m.group_id = :id'
            . ' ORDER BY m.position IS NULL, m.position ASC, m.id ASC',
            ['id' => $group->getDbId()]
        );

        $pids = [];
        foreach ($rows as $row) {
            $pids[] = new Pid((string) $row['pid']);
        }

        return $pids;
    }
}
