<?php
declare(strict_types = 1);

namespace App\Catalogue;

use BBC\ProgrammesCachingLibrary\CacheInterface;
use Doctrine\DBAL\Connection;

/**
 * THE WHOLE CATALOGUE, SEEN FROM THE FRONT OF THE SITE: every clip, every
 * top-level programme A to Z, the editorial collections the front page
 * shelves programmes on, and the brands that are on no shelf.
 *
 * Used by /programmes (HomeController), /programmes/clips
 * (Clips\IndexController) and /programmes/a-z/all (AtozAllController).
 *
 * ===================== WHY THIS QUERIES DIRECTLY ==========================
 *
 * `bbc/programmes-pages-service` is pinned and every listing it offers is
 * scoped to one programme or one channel; none of these site-wide questions
 * is in it. So, like App\Catalogue\ServiceProgrammes and GroupMembers, this
 * is SQL in application code. Lists of clips come back as PIDS, which the
 * caller hands to ProgrammesService::findByPids() - that keeps the order and
 * hydrates real domain objects, so the clip cards are the ordinary Ds2013
 * programme cards and there is no second idea of what a clip card is.
 *
 * ===================== EMBARGO ============================================
 *
 * The repositories hide embargoed rows with a Doctrine filter that does not
 * apply to SQL written here, so every query says `is_embargoed = 0` itself.
 *
 * ===================== CACHING ============================================
 *
 * Through the app's CacheInterface, on the `cache.programmes` pool.
 * App\Admin\ProgrammeCacheReset clears that pool on every admin write, so a
 * newly imported clip or a newly shelved brand shows straight away rather
 * than after the TTL.
 *
 * The SQL is portable between MariaDB and SQLite (the test database): no
 * GREATEST(), no MySQL-only functions.
 */
class SiteCatalogue
{
    /** Streamable, visible clips, aliased `c`. Shared by the list and the count. */
    private const STREAMABLE_CLIP = "c.type = 'clip' AND c.streamable = 1 AND c.is_embargoed = 0";

    /**
     * What a front-page programme tile can be. Groups (collections, seasons,
     * galleries) are shelves or pages of their own, not things on a shelf.
     */
    private const PROGRAMME_TYPES = "('brand', 'series', 'episode', 'clip')";

    /** @var Connection */
    private $connection;

    /** @var CacheInterface */
    private $cache;

    public function __construct(Connection $connection, CacheInterface $cache)
    {
        $this->connection = $connection;
        $this->cache = $cache;
    }

    // ===================================================================
    // Clips

    /**
     * Pids of streamable clips, newest first.
     *
     * NEWEST is the release date when there is one, the date an editor typed
     * and a reader would recognise; imported clips without one fall back to
     * when they became streamable, then to when the row was made. `id` breaks
     * ties, so a page boundary never shuffles clips released on the same day.
     *
     * @return string[]
     */
    public function latestClipPids(int $limit, int $offset = 0): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);

        return $this->cached(__FUNCTION__, [$limit, $offset], function () use ($limit, $offset): array {
            $rows = $this->connection->fetchAll(
                'SELECT c.pid FROM core_entity c WHERE ' . self::STREAMABLE_CLIP
                . ' ORDER BY COALESCE(c.release_date, c.streamable_from, c.created_at) DESC, c.id DESC'
                . ' LIMIT ' . $limit . ' OFFSET ' . $offset
            );

            return array_map('strval', array_column($rows, 'pid'));
        });
    }

    public function countStreamableClips(): int
    {
        return (int) $this->cached(__FUNCTION__, [], function (): int {
            return (int) $this->connection->fetchColumn(
                'SELECT COUNT(*) FROM core_entity c WHERE ' . self::STREAMABLE_CLIP
            );
        });
    }

    /**
     * Top-level programmes that have streamable clips, with how many, for the
     * clips page's "browse by programme" list. Alphabetical: an index, not a
     * feed.
     *
     * A clip with no parent is its own top-level entity (tleo_id = its own
     * id) and is left out: it is already in the list of clips, and a
     * "programme" of one clip linking to a clips page of itself is noise.
     *
     * @return array<int, array{pid: string, title: string, clip_count: int}>
     */
    public function programmesWithClips(): array
    {
        return $this->cached(__FUNCTION__, [], function (): array {
            $rows = $this->connection->fetchAll(
                'SELECT t.pid, t.title, COUNT(c.id) AS clip_count'
                . ' FROM core_entity c INNER JOIN core_entity t ON t.id = c.tleo_id'
                . ' WHERE ' . self::STREAMABLE_CLIP
                . " AND t.type <> 'clip' AND t.is_embargoed = 0"
                . ' GROUP BY t.id, t.pid, t.title'
                . ' ORDER BY t.title ASC, t.id ASC'
            );

            return array_map(function (array $row): array {
                return [
                    'pid' => (string) $row['pid'],
                    'title' => (string) $row['title'],
                    'clip_count' => (int) $row['clip_count'],
                ];
            }, $rows);
        });
    }

    // ===================================================================
    // Front-page shelves

    /**
     * One shelf per top-level COLLECTION, in the admin's order, each with up
     * to $perShelf member programmes in the membership panel's order.
     * Collections with no visible member are left out: an empty shelf is a
     * heading over nothing.
     *
     * COLLECTION ORDER is CatalogueQueries' (`position` with unpositioned
     * last, then title), so the order an editor sees in the admin is the
     * order a reader sees. MEMBER ORDER is GroupMembers' and
     * CatalogueQueries::membersFor()'s, character for character, for the same
     * reason.
     *
     * One query for every member of every shelf rather than one per shelf:
     * the front page is the most visited page there is.
     *
     * @return array<int, array{pid: string, title: string, members: array[]}>
     *         members as programmeTile()
     */
    public function shelves(int $perShelf, ?array $chosenPids = null): array
    {
        $perShelf = max(1, $perShelf);
        $chosenPids = $chosenPids === null ? null : array_values(array_map('strval', $chosenPids));

        return $this->cached(__FUNCTION__, [$perShelf, $chosenPids === null ? '*' : implode(',', $chosenPids)], function () use ($perShelf, $chosenPids): array {
            $collections = $this->shelfCollections($chosenPids);
            if (!$collections) {
                return [];
            }

            $members = $this->connection->executeQuery(
                'SELECT m.group_id, ' . $this->tileColumns('e')
                . ' FROM membership m'
                . ' INNER JOIN core_entity e ON e.id = m.member_core_entity_id'
                . ' LEFT JOIN image own ON own.id = e.image_id AND own.is_embargoed = 0'
                . ' WHERE m.group_id IN (?)'
                . ' AND e.is_embargoed = 0 AND e.type IN ' . self::PROGRAMME_TYPES
                . ' ORDER BY m.group_id, m.position IS NULL, m.position ASC, m.id ASC',
                [array_map('intval', array_column($collections, 'id'))],
                [Connection::PARAM_INT_ARRAY]
            )->fetchAll();

            $byGroup = [];
            foreach ($members as $row) {
                $groupId = (int) $row['group_id'];
                if (count($byGroup[$groupId] ?? []) < $perShelf) {
                    $byGroup[$groupId][] = $this->programmeTile($row);
                }
            }

            $shelves = [];
            foreach ($collections as $collection) {
                $tiles = $byGroup[(int) $collection['id']] ?? [];
                if ($tiles) {
                    $shelves[] = [
                        'pid' => (string) $collection['pid'],
                        'title' => (string) $collection['title'],
                        'members' => $tiles,
                    ];
                }
            }

            return $shelves;
        });
    }

    /**
     * The collections that are shelves, in shelf order.
     *
     *   null      AUTOMATIC: every top-level collection, by its own position
     *             then title - what the front page always did.
     *   string[]  CHOSEN in the admin (App\Site\SiteSettings::homepageShelves()):
     *             those pids in that order, at any depth (a collection inside
     *             a programme can be a shelf too). One since deleted or
     *             embargoed is skipped; an empty choice is no shelves.
     *
     * @param string[]|null $chosenPids
     * @return array<int, array{id: string, pid: string, title: string}>
     */
    private function shelfCollections(?array $chosenPids): array
    {
        if ($chosenPids === null) {
            return $this->connection->fetchAll(
                'SELECT g.id, g.pid, g.title FROM core_entity g'
                . " WHERE g.type = 'collection' AND g.parent_id IS NULL AND g.is_embargoed = 0"
                . ' ORDER BY CASE WHEN g.position IS NULL THEN 1 ELSE 0 END, g.position ASC, g.title ASC, g.id ASC'
            );
        }

        if ($chosenPids === []) {
            return [];
        }

        $rows = $this->connection->executeQuery(
            "SELECT g.id, g.pid, g.title FROM core_entity g WHERE g.type = 'collection' AND g.is_embargoed = 0 AND g.pid IN (?)",
            [$chosenPids],
            [Connection::PARAM_STR_ARRAY]
        )->fetchAll();

        $byPid = [];
        foreach ($rows as $row) {
            $byPid[(string) $row['pid']] = $row;
        }

        $ordered = [];
        foreach ($chosenPids as $pid) {
            if (isset($byPid[$pid])) {
                $ordered[] = $byPid[$pid];
            }
        }

        return $ordered;
    }

    /**
     * Top-level brands and series that are on NO shelf, most recently active
     * first, so that nothing on the front page is only reachable through the
     * A-Z. "On a shelf" means a member of a top-level collection - exactly
     * the set shelves() draws from.
     *
     * ACTIVITY is the latest change to the programme or anything under it
     * (everything sharing its tleo_id, which includes itself).
     *
     * @return array<int, array{pid: string, title: string, image_pid: ?string}>
     */
    public function unshelvedProgrammes(int $limit, ?array $chosenShelfPids = null): array
    {
        $limit = max(1, $limit);
        $chosenShelfPids = $chosenShelfPids === null ? null : array_values(array_map('strval', $chosenShelfPids));

        return $this->cached(__FUNCTION__, [$limit, $chosenShelfPids === null ? '*' : implode(',', $chosenShelfPids)], function () use ($limit, $chosenShelfPids): array {
            // "On a shelf" means a member of one of the collections that ARE
            // shelves, so it follows shelves(): every top-level collection,
            // or exactly the chosen ones.
            $shelfIds = array_map('intval', array_column($this->shelfCollections($chosenShelfPids), 'id'));
            $onAShelf = $shelfIds === []
                ? ''
                : ' AND NOT EXISTS (SELECT 1 FROM membership m WHERE m.member_core_entity_id = t.id'
                    . ' AND m.group_id IN (' . implode(',', $shelfIds) . '))';

            $rows = $this->connection->fetchAll(
                'SELECT ' . $this->tileColumns('t')
                . ' FROM core_entity t'
                . ' LEFT JOIN image own ON own.id = t.image_id AND own.is_embargoed = 0'
                . ' LEFT JOIN core_entity a ON a.tleo_id = t.id AND a.is_embargoed = 0'
                . " WHERE t.parent_id IS NULL AND t.type IN ('brand', 'series') AND t.is_embargoed = 0"
                . $onAShelf
                . ' GROUP BY t.id, t.pid, t.title, t.type, own.pid'
                . ' ORDER BY COALESCE(MAX(a.updated_at), t.updated_at) DESC, t.id DESC'
                . ' LIMIT ' . $limit
            );

            return array_map([$this, 'programmeTile'], $rows);
        });
    }

    // ===================================================================
    // A to Z

    /**
     * Every top-level programme on the site, grouped by initial letter.
     *
     * TOP-LEVEL brands, series, collections and episodes: the things a
     * reader would look a programme up by. Clips with no parent are LEFT OUT,
     * deliberately. An import makes hundreds of them, and an index whose
     * every letter is a column of clip titles is a dump, not an index; they
     * all have a home at /programmes/clips, which is one click away in the
     * site nav.
     *
     * Letters are ServiceProgrammes::letterOf()'s, so the site-wide and the
     * per-channel A-Z file "The Archers" and "24 Hours" in the same place.
     *
     * @return array<string, array[]> letter => rows (pid, title, type, short_synopsis)
     */
    public function atozByLetter(): array
    {
        return $this->cached(__FUNCTION__, [], function (): array {
            $rows = $this->connection->fetchAll(
                'SELECT c.pid, c.title, c.type, c.short_synopsis FROM core_entity c'
                . " WHERE c.parent_id IS NULL AND c.type IN ('brand', 'series', 'collection', 'episode')"
                . ' AND c.is_embargoed = 0'
                . ' ORDER BY c.title ASC, c.id ASC'
            );

            $grouped = [];
            foreach ($rows as $row) {
                $grouped[ServiceProgrammes::letterOf((string) $row['title'])][] = $row;
            }

            // "0-9" sorts before "A" as a string, but titles beginning with
            // a symbol sort anywhere; put the bucket first explicitly.
            uksort($grouped, function (string $a, string $b): int {
                return [$a !== '0-9', $a] <=> [$b !== '0-9', $b];
            });

            return $grouped;
        });
    }

    // ===================================================================

    /**
     * The columns a programme tile needs, for an entity aliased $alias with
     * its own image joined as `own`.
     *
     * THE PICTURE falls back to the most recently changed picture among the
     * programme's descendants. Brands made in the admin rarely have one of
     * their own, and a shelf of blank tiles is worse than a shelf of the
     * programme's own episodes' and clips' stills.
     */
    private function tileColumns(string $alias): string
    {
        return "{$alias}.pid, {$alias}.title, {$alias}.type, own.pid AS own_image_pid,"
            . ' (SELECT di.pid FROM core_entity d INNER JOIN image di ON di.id = d.image_id'
            . "   WHERE d.tleo_id = {$alias}.id AND d.id <> {$alias}.id"
            . '   AND d.is_embargoed = 0 AND di.is_embargoed = 0'
            . '   ORDER BY d.updated_at DESC, d.id DESC LIMIT 1) AS descendant_image_pid';
    }

    /**
     * @param array<string, mixed> $row
     * @return array{pid: string, title: string, type: string, image_pid: ?string}
     */
    private function programmeTile(array $row): array
    {
        $image = $row['own_image_pid'] ?? null;
        if ($image === null || $image === '') {
            $image = $row['descendant_image_pid'] ?? null;
        }

        return [
            'pid' => (string) $row['pid'],
            'title' => (string) $row['title'],
            'type' => (string) $row['type'],
            'image_pid' => $image === null || $image === '' ? null : (string) $image,
        ];
    }

    /**
     * Pids of the collections inside a programme, at any depth (a brand's
     * own and its series'), by their position and then title. What the
     * programme's "Collections" nav item and page list.
     *
     * By ANCESTRY rather than parent, so a collection an editor put under a
     * series still shows on the brand.
     *
     * @return string[]
     */
    public function collectionPidsWithin(int $programmeDbId): array
    {
        return $this->cached(__FUNCTION__, [$programmeDbId], function () use ($programmeDbId): array {
            // `ancestry` is "root,...,self," - the programme is either the
            // root or somewhere after a comma.
            $rows = $this->connection->fetchAll(
                'SELECT g.pid FROM core_entity g'
                . " WHERE g.type = 'collection' AND g.is_embargoed = 0 AND g.id <> :id"
                . ' AND (g.ancestry LIKE :asRoot OR g.ancestry LIKE :asAncestor)'
                . ' ORDER BY CASE WHEN g.position IS NULL THEN 1 ELSE 0 END, g.position ASC, g.title ASC, g.id ASC',
                ['id' => $programmeDbId, 'asRoot' => $programmeDbId . ',%', 'asAncestor' => '%,' . $programmeDbId . ',%']
            );

            return array_map('strval', array_column($rows, 'pid'));
        });
    }

    /**
     * @param mixed[] $arguments
     * @return mixed
     */
    private function cached(string $function, array $arguments, callable $build)
    {
        $ttl = CacheInterface::NORMAL;
        $key = $this->cache->keyHelper(__CLASS__, $function, ...array_merge($arguments, [(string) $ttl]));

        return $this->cache->getOrSet($key, $ttl, $build);
    }
}
