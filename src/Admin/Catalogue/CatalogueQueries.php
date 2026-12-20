<?php
declare(strict_types = 1);

namespace App\Admin\Catalogue;

use Doctrine\DBAL\Connection;

/**
 * The read queries Admin's own screens need.
 *
 * Deliberately NOT the pages service. That service exists to build cached,
 * immutable domain objects for public pages: it hides embargoed rows, caches
 * aggressively and returns value objects that cannot be written back. An
 * editor needs the opposite - everything, including the embargoed and the
 * half-finished, uncached, and identified by the database id they are about to
 * edit. So these are plain DBAL queries returning arrays, and the writes go
 * through Doctrine entities.
 *
 * Everything here is a list or a <select>'s options. Nothing in this class
 * writes.
 */
class CatalogueQueries
{
    public const PER_PAGE = 50;

    /**
     * The core_entity discriminator values, in the order a publishing system
     * thinks about them, with the labels Admin shows.
     */
    public const ENTITY_TYPES = [
        'brand' => 'Brand',
        'series' => 'Series',
        'episode' => 'Episode',
        'clip' => 'Clip',
        'gallery' => 'Gallery',
        'collection' => 'Collection',
        'season' => 'Season',
        'franchise' => 'Franchise',
    ];

    /**
     * WHAT TO CALL A ROW'S TYPE, in the author's words.
     *
     * A podcast is not a type in the schema - it is a brand or a series with
     * `is_podcastable` set, which is what turns on the downloads page and the
     * feed - but it is absolutely a kind of thing to the person who made one.
     * Calling the show that "Add a podcast episode" created a "Brand", in a
     * list beside the television brands, tells them nothing about the
     * difference they can see on the site.
     *
     * Only brand and series, because those are the only types that can be
     * podcastable (`podcastableShows()`, and
     * App\Controller\Podcast\PodcastController takes a brand, a series or a
     * collection - a collection's feed is not something this admin offers to
     * turn on).
     *
     * @param array<string, mixed> $row a core_entity row, or anything with
     *                                  `type` and `is_podcastable`
     */
    public static function typeLabel(array $row): string
    {
        $type = (string) ($row['type'] ?? '');
        $label = self::ENTITY_TYPES[$type] ?? $type;

        if (!empty($row['is_podcastable']) && in_array($type, ['brand', 'series'], true)) {
            return 'Podcast ' . lcfirst($label);
        }

        return $label;
    }

    /** The types that can contain other programmes. */
    public const CONTAINER_TYPES = ['brand', 'series', 'collection', 'season', 'franchise'];

    /** The types that carry versions, broadcasts and media. */
    public const ITEM_TYPES = ['episode', 'clip'];

    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * A page of core entities, newest first, optionally filtered by type and
     * by a title/pid search.
     *
     * @return array ['rows' => array[], 'total' => int]
     */
    public function coreEntities(?string $type, string $search, int $page): array
    {
        $where = [];
        $params = [];

        if ($type !== null && $type !== '' && isset(self::ENTITY_TYPES[$type])) {
            $where[] = 'c.type = :type';
            $params['type'] = $type;
        }

        if ($search !== '') {
            $where[] = '(c.title LIKE :search OR c.pid = :pid)';
            $params['search'] = '%' . $search . '%';
            $params['pid'] = $search;
        }

        $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM core_entity c' . $clause,
            $params
        );

        $offset = max(0, ($page - 1)) * self::PER_PAGE;

        $rows = $this->connection->fetchAll(
            'SELECT c.id, c.pid, c.type, c.title, c.ancestry, c.parent_id, c.position,'
            . ' c.aggregated_episodes_count, c.available_clips_count, c.aggregated_broadcasts_count,'
            . ' c.streamable, c.is_embargoed, c.is_podcastable, c.first_broadcast_date,'
            . ' p.title AS parent_title, p.pid AS parent_pid'
            . ' FROM core_entity c LEFT JOIN core_entity p ON p.id = c.parent_id'
            . $clause
            . ' ORDER BY c.id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array<string, mixed>|null */
    public function coreEntity(int $id): ?array
    {
        $row = $this->connection->fetchAssoc(
            'SELECT c.*, p.title AS parent_title FROM core_entity c'
            . ' LEFT JOIN core_entity p ON p.id = c.parent_id WHERE c.id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * The shows that are offered as podcasts and can hold an episode.
     *
     * A brand or a series with `is_podcastable` set. NOT a collection: a
     * collection is podcastable and has a feed, but it is a Group, so an
     * episode cannot be its child (its contents are `membership`) - and this
     * list exists to answer "which show does this new episode go into".
     *
     * Ordered so that the first row is the one a single-show install has, and
     * `episodes` is there so the quick-add screen can say what is already in
     * each one rather than showing a bare list of titles.
     *
     * @return array[] each: id, pid, type, title, episodes
     */
    public function podcastShows(): array
    {
        return $this->connection->fetchAll(
            'SELECT id, pid, type, title, aggregated_episodes_count AS episodes'
            . ' FROM core_entity'
            . " WHERE is_podcastable = 1 AND type IN ('brand', 'series')"
            . ' ORDER BY title ASC, id ASC'
        );
    }

    /**
     * Options for a "parent" select: everything that can contain the type
     * being edited, minus the entity itself and its own descendants (which
     * would make a cycle).
     *
     * @param string[] $types
     * @return array<string, string>
     */
    public function containerChoices(array $types, ?int $excludeSubtreeOf = null): array
    {
        $sql = 'SELECT id, pid, type, title, ancestry FROM core_entity WHERE type IN (?)';
        $params = [$types];
        $paramTypes = [Connection::PARAM_STR_ARRAY];

        if ($excludeSubtreeOf !== null) {
            $ancestry = (string) $this->connection->fetchColumn(
                'SELECT ancestry FROM core_entity WHERE id = :id',
                ['id' => $excludeSubtreeOf]
            );
            if ($ancestry !== '') {
                $sql .= ' AND ancestry NOT LIKE ?';
                $params[] = $ancestry . '%';
                $paramTypes[] = null;
            }
        }

        $sql .= ' ORDER BY title';

        $choices = [];
        foreach ($this->connection->fetchAll($sql, $params, $paramTypes) as $row) {
            $choices[(string) $row['id']] = sprintf(
                '%s - %s (%s)',
                self::ENTITY_TYPES[$row['type']] ?? $row['type'],
                $row['title'],
                $row['pid']
            );
        }

        return $choices;
    }

    // =======================================================================
    // SEARCH-FIRST PICKERS
    //
    // The methods above answer "give me every option" and are what a <select>
    // needs. These answer "give me the few that match what is being typed",
    // which is what a picker needs, and they are the whole difference between
    // a field that works on this catalogue and one that works on a real one.
    //
    // THREE THINGS EVERY ONE OF THEM DOES, because a picker that does two of
    // the three is still unusable:
    //
    //   1. matches TITLE *or* PID. An author who has a pid in a spreadsheet
    //      and an author who remembers half a name are the same person on
    //      different days.
    //   2. returns a HIERARCHY PATH, not a bare title. "Series 2" is not an
    //      answer when a catalogue has twelve of them; "Bramble Hill >
    //      Series 2" is. This is pathFor() and it costs one extra query for
    //      the whole result set, not one per row.
    //   3. is CAPPED and says whether it was. A picker that silently shows
    //      the first fifty of four hundred teaches people the thing they
    //      want is not there.
    //
    // Cycle safety is NOT re-implemented here: `$excludeSubtreeOf` is the
    // same `ancestry NOT LIKE` exclusion containerChoices() has always used,
    // because a picker that can select an invalid parent is a worse bug than
    // a <select> that cannot be searched.
    // =======================================================================

    /** What a picker shows at once. Deliberately smaller than PER_PAGE. */
    public const PICKER_LIMIT = 25;

    /**
     * Core entities matching `$search`, scoped to `$types`, with their
     * hierarchy path, for a search-first picker.
     *
     * `$excludeSubtreeOf` is a core_entity id whose own row and whole subtree
     * are removed from the result - the cycle-safety rule from
     * containerChoices(), kept because it is the one thing a picker must not
     * lose when it stops being a <select>.
     *
     * `$preferIds` are floated to the top in the order given, which is how
     * "recently used first" is served: the caller remembers what was chosen
     * (the editing shell keeps it per browser) and this orders by it. An
     * author works inside one programme for an afternoon and should not have
     * to type its name every time.
     *
     * `$podcastableOnly` narrows the result to rows with `is_podcastable`
     * set, which is the one picker job - choosing which show a new podcast
     * episode goes into - whose allow-list is not expressible as a type
     * list. It is a scope, and like every other scope here it is decided by
     * the server and never passed in by the client.
     *
     * @param string[] $types     core_entity discriminators; empty means any
     * @param int[]    $preferIds ids to float to the top, best first
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchCoreEntities(
        array $types,
        string $search,
        ?int $excludeSubtreeOf = null,
        int $limit = self::PICKER_LIMIT,
        array $preferIds = [],
        bool $podcastableOnly = false
    ): array {
        $types = array_values(array_filter($types, function (string $type): bool {
            return isset(self::ENTITY_TYPES[$type]);
        }));

        $where = [];
        $params = [];
        $paramTypes = [];

        if ($types !== []) {
            $where[] = 'c.type IN (?)';
            $params[] = $types;
            $paramTypes[] = Connection::PARAM_STR_ARRAY;
        }

        if ($podcastableOnly) {
            $where[] = 'c.is_podcastable = 1';
        }

        $search = trim($search);
        if ($search !== '') {
            $where[] = '(c.title LIKE ? OR c.search_title LIKE ? OR c.pid = ?)';
            $params[] = '%' . $search . '%';
            $paramTypes[] = null;
            $params[] = '%' . $search . '%';
            $paramTypes[] = null;
            $params[] = $search;
            $paramTypes[] = null;
        }

        // Cycle safety. `ancestry` is `45,43,9,` - a prefix match on it is
        // "is a descendant of, or is", which is exactly what must not be
        // selectable as a parent.
        if ($excludeSubtreeOf !== null) {
            $ancestry = (string) $this->connection->fetchColumn(
                'SELECT ancestry FROM core_entity WHERE id = :id',
                ['id' => $excludeSubtreeOf]
            );
            if ($ancestry !== '') {
                $where[] = 'c.ancestry NOT LIKE ?';
                $params[] = $ancestry . '%';
                $paramTypes[] = null;
            }
            // A row with no ancestry written yet cannot be excluded by the
            // prefix, so exclude it by id as well rather than offering the
            // thing itself as its own parent.
            $where[] = 'c.id <> ?';
            $params[] = $excludeSubtreeOf;
            $paramTypes[] = null;
        }

        $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $limit = max(1, min($limit, self::PER_PAGE));

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM core_entity c' . $clause,
            $params,
            0,
            $paramTypes
        );

        // An exact pid match first, then a title that STARTS with what was
        // typed, then the rest - so typing "Ser" does not put "Winter
        // Series" above "Series 1".
        $order = ' ORDER BY (c.pid = ?) DESC, (c.title LIKE ?) DESC, c.title ASC, c.id DESC';
        $orderParams = array_merge($params, [$search, $search . '%']);
        $orderTypes = array_merge($paramTypes, [null, null]);

        $rows = $this->connection->fetchAll(
            'SELECT c.id, c.pid, c.type, c.title, c.ancestry, c.parent_id, c.position,'
            . ' c.is_embargoed, c.aggregated_episodes_count, c.available_clips_count'
            . ' FROM core_entity c' . $clause . $order . ' LIMIT ' . $limit,
            $orderParams,
            $orderTypes
        );

        return [
            'rows' => $this->decorate($this->floatToTop($rows, $preferIds)),
            'total' => $total,
            'limit' => $limit,
            'capped' => $total > $limit,
        ];
    }

    /**
     * One level of the catalogue tree: the children of `$parentId`, or the
     * top-level programmes when it is null.
     *
     * A tree is browsed one level at a time rather than fetched whole,
     * because the whole thing is the catalogue and nobody wants it.
     * `child_count` is what tells the client whether a node has a twisty,
     * and it is one grouped subquery rather than a query per row.
     *
     * @return array[]
     */
    public function childrenOf(?int $parentId): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT c.id, c.pid, c.type, c.title, c.ancestry, c.parent_id, c.position,'
            . ' c.is_embargoed, c.promotions_count,'
            . ' (SELECT COUNT(*) FROM core_entity k WHERE k.parent_id = c.id) AS child_count'
            . ' FROM core_entity c WHERE '
            . ($parentId === null ? 'c.parent_id IS NULL' : 'c.parent_id = :parent')
            // Position is the author's order where it is set, and it is not
            // set on everything; title is the stable fallback, never id,
            // because an id order looks random to the person reading it.
            . ' ORDER BY CASE WHEN c.position IS NULL THEN 1 ELSE 0 END, c.position ASC, c.title ASC',
            $parentId === null ? [] : ['parent' => $parentId]
        );

        return $this->decorate($rows);
    }

    /**
     * ONE LEVEL OF THE CATALOGUE, FOR THE ADMIN LIST THAT DRILLS INTO IT.
     *
     * The same level childrenOf() returns and deliberately not the same
     * query, because the two answer different questions:
     *
     *   childrenOf()  feeds the editing surface's tree panel and a
     *                 programme's episode list. It is a whole level, never
     *                 paged, and it carries what a NODE needs - a twisty, a
     *                 title, an editing address.
     *   level()       feeds /admin/programmes, which is a list somebody
     *                 scrolls. It is PAGED, because a brand may have six
     *                 hundred episodes and a screen is fifty, and it carries
     *                 the DENORMALISED COUNTERS the list shows - the same
     *                 numbers the public pages read, which is the only reason
     *                 that list is worth looking at.
     *
     * `child_count` and `member_count` are both here and they are not the
     * same thing. Drilling into a brand follows `parent_id`; what is inside a
     * gallery or a collection is `membership` (see membersFor()), so a
     * collection with twelve programmes in it has twelve members and no
     * children, and offering "inside (0)" on it would be a lie about where
     * its contents are. The list offers one affordance or the other on the
     * strength of these two numbers.
     *
     * Ordering is childrenOf()'s, to the character: a level has one order and
     * seeing it differently in the tree and in the list would be a bug
     * nobody could name.
     *
     * @return array ['rows' => array[], 'total' => int]
     */
    public function level(?int $parentId, int $page = 1): array
    {
        $where = $parentId === null ? 'c.parent_id IS NULL' : 'c.parent_id = :parent';
        $params = $parentId === null ? [] : ['parent' => $parentId];

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM core_entity c WHERE ' . $where,
            $params
        );

        $offset = max(0, $page - 1) * self::PER_PAGE;

        $rows = $this->connection->fetchAll(
            'SELECT c.id, c.pid, c.type, c.title, c.parent_id, c.position,'
            . ' c.aggregated_episodes_count, c.available_clips_count, c.aggregated_broadcasts_count,'
            . ' c.streamable, c.is_embargoed, c.is_podcastable,'
            . ' (SELECT COUNT(*) FROM core_entity k WHERE k.parent_id = c.id) AS child_count,'
            . ' (SELECT COUNT(*) FROM membership m WHERE m.group_id = c.id) AS member_count'
            . ' FROM core_entity c WHERE ' . $where
            . ' ORDER BY CASE WHEN c.position IS NULL THEN 1 ELSE 0 END, c.position ASC, c.title ASC'
            . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Everything above `$id`, outermost first - the trail back up.
     *
     * Read out of the denormalised `ancestry` column rather than walked, for
     * the reason decorate() reads it: it is one query however deep the tree
     * is, and App\Admin\Denormalisation\Denormaliser keeps it true.
     *
     * @return array[] each: id, pid, type, title
     */
    public function ancestorsOf(int $id): array
    {
        $ancestry = (string) $this->connection->fetchColumn(
            'SELECT ancestry FROM core_entity WHERE id = :id',
            ['id' => $id]
        );

        $ids = $this->ancestryIds($ancestry);
        // The last element is the row itself; the trail is everything above.
        array_pop($ids);

        if ($ids === []) {
            return [];
        }

        $found = $this->connection->fetchAll(
            'SELECT id, pid, type, title FROM core_entity WHERE id IN (?)',
            [$ids],
            [Connection::PARAM_INT_ARRAY]
        );

        $byId = [];
        foreach ($found as $one) {
            $byId[(int) $one['id']] = $one;
        }

        // In ANCESTRY order, not the order the IN() came back in.
        $trail = [];
        foreach ($ids as $one) {
            if (isset($byId[$one])) {
                $trail[] = $byId[$one];
            }
        }

        return $trail;
    }

    /**
     * A programme's own children, for the episode list on its page.
     *
     * Deliberately the same query as childrenOf(): a programme's episode list
     * IS its children. There is no separate ordered list to keep in step, and
     * saying so in one method rather than two is how it stays true.
     *
     * @return array[]
     */
    public function childrenFor(int $parentId): array
    {
        return $this->childrenOf($parentId);
    }

    /**
     * The credits on one programme, in the order the page shows them.
     *
     * ONE query with both joins, not a credit's contributor fetched per row:
     * this is read by the editing surface's credits panel every time the page
     * behind it changes, and `ds2013('credits', ...)` on the public page
     * reads the same rows through the domain layer.
     *
     * `position ASC` with the id as the tie-break, because
     * ContributionRepository orders by position and a null position has to
     * sort somewhere deterministic or the panel and the page disagree about
     * which credit is third.
     *
     * @return array[]
     */
    public function contributionsFor(int $coreEntityId): array
    {
        return $this->connection->fetchAll(
            'SELECT c.id, c.pid, c.position, c.character_name,'
            . ' b.id AS contributor_id, b.pid AS contributor_pid,'
            . ' b.name AS contributor_name, b.presentation_name,'
            . ' r.id AS credit_role_id, r.name AS credit_role_name'
            . ' FROM contribution c'
            . ' INNER JOIN contributor b ON b.id = c.contributor_id'
            . ' LEFT JOIN credit_role r ON r.id = c.credit_role_id'
            . ' WHERE c.contribution_to_core_entity_id = :id'
            . ' ORDER BY c.position IS NULL, c.position ASC, c.id ASC',
            ['id' => $coreEntityId]
        );
    }

    /**
     * What is INSIDE a gallery or a collection - the `membership` table.
     *
     * MEMBERSHIP, NOT PARENTAGE, and the distinction is the whole reason this
     * query exists separately from childrenOf(): a gallery's pictures and a
     * collection's programmes are membership rows
     * (`member_image_id` / `member_core_entity_id`, one nullable column
     * each), which is what ImageRepository::findByGroup() and
     * CoreEntityRepository::findByCoreEntityMembership() read. A gallery can
     * have children in `core_entity` and no members, and then it has a page
     * and the page is empty.
     *
     * One row shape for both kinds, with `kind` saying which, so the panel
     * does not have to ask twice.
     *
     * @return array[]
     */
    public function membersFor(int $groupId): array
    {
        return $this->connection->fetchAll(
            'SELECT m.id, m.pid, m.position,'
            . " CASE WHEN m.member_image_id IS NULL THEN 'programme' ELSE 'picture' END AS kind,"
            . ' i.id AS image_id, i.pid AS image_pid, i.title AS image_title,'
            . ' i.extension AS image_extension,'
            . ' e.id AS entity_id, e.pid AS entity_pid, e.title AS entity_title,'
            . ' e.type AS entity_type'
            . ' FROM membership m'
            . ' LEFT JOIN image i ON i.id = m.member_image_id'
            . ' LEFT JOIN core_entity e ON e.id = m.member_core_entity_id'
            . ' WHERE m.group_id = :id'
            . ' ORDER BY m.position IS NULL, m.position ASC, m.id ASC',
            ['id' => $groupId]
        );
    }

    /** One past the highest position among a group's members. */
    public function nextMemberPosition(int $groupId): int
    {
        return 1 + (int) $this->connection->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM membership WHERE group_id = :id',
            ['id' => $groupId]
        );
    }

    /** One past the highest position among a programme's credits. */
    public function nextContributionPosition(int $coreEntityId): int
    {
        return 1 + (int) $this->connection->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM contribution'
            . ' WHERE contribution_to_core_entity_id = :id',
            ['id' => $coreEntityId]
        );
    }

    /**
     * The promotions whose context is `$contextId`, in the order the public
     * page shows them.
     *
     * ASCENDING weighting, because that is what
     * PromotionRepository::findActivePromotionsByContext() orders by
     * (`addOrderBy('promotion.weighting', 'ASC')`) - so a LOWER weighting
     * sorts FIRST. Getting this backwards makes drag-to-reorder move a card
     * to the opposite end of the panel, which is the kind of bug that reads
     * as "the editor is broken" rather than as an off-by-one.
     *
     * @return array[]
     */
    public function promotionsFor(int $contextId): array
    {
        return $this->connection->fetchAll(
            'SELECT p.id, p.pid, p.title, p.short_synopsis, p.uri, p.weighting, p.is_active,'
            . ' p.cascades_to_descendants, p.start_date, p.end_date, p.promoted_for,'
            . ' p.promotion_of_core_entity_id, p.promotion_of_image_id,'
            . ' t.pid AS target_pid, t.title AS target_title, t.type AS target_type,'
            . ' i.pid AS image_pid, i.title AS image_title'
            . ' FROM promotion p'
            . ' LEFT JOIN core_entity t ON t.id = p.promotion_of_core_entity_id'
            . ' LEFT JOIN image i ON i.id = p.promotion_of_image_id'
            . ' WHERE p.context_id = :context'
            . ' ORDER BY p.weighting ASC, p.id ASC',
            ['context' => $contextId]
        );
    }

    /**
     * Pictures matching `$search`, with a thumbnail reference.
     *
     * The audit found imageChoices() feeding a <select> of every picture in
     * the library, labelled `The towpath at dawn (p9000029)`. Nobody picks a
     * picture from a reference; `thumbnail` is what makes this answerable by
     * looking.
     *
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchImages(string $search, int $limit = self::PICKER_LIMIT): array
    {
        return $this->searchSimple(
            'image',
            ['title'],
            ['id', 'pid', 'title', 'extension'],
            $search,
            $limit,
            'id DESC'
        );
    }

    /**
     * Published articles by title, newest first: what the front page can
     * feature (/admin/homepage). `id` is the CONTENT id, because that is what
     * the featured setting stores and what the field's options are keyed by.
     *
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchPublishedArticles(string $search, int $limit = self::PICKER_LIMIT): array
    {
        $from = ' FROM admin_document d LEFT JOIN core_entity p ON p.pid = d.parent_pid';
        $where = " WHERE d.type = 'article' AND d.state = 'published'";
        $params = [];
        $search = trim($search);
        if ($search !== '') {
            $where .= ' AND d.title LIKE :q';
            $params['q'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        $total = (int) $this->connection->fetchColumn('SELECT COUNT(*)' . $from . $where, $params);
        $rows = $this->connection->fetchAll(
            'SELECT d.id AS document_id, d.content_id, d.title, p.title AS programme_title' . $from . $where
            . ' ORDER BY COALESCE(d.published_at, d.updated_at) DESC, d.id DESC LIMIT ' . max(1, $limit),
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit, 'capped' => $total > count($rows)];
    }

    /**
     * People matching `$search`, for a credit.
     *
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchContributors(string $search, int $limit = self::PICKER_LIMIT): array
    {
        return $this->searchSimple(
            'contributor',
            ['name', 'presentation_name', 'sort_name'],
            ['id', 'pid', 'name', 'presentation_name'],
            $search,
            $limit,
            'name ASC'
        );
    }

    /**
     * Channels matching `$search`, for a broadcast.
     *
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchServices(string $search, int $limit = self::PICKER_LIMIT): array
    {
        $search = trim($search);
        $where = '';
        $params = [];

        if ($search !== '') {
            $where = ' WHERE (s.name LIKE :like OR s.sid = :exact OR n.name LIKE :like'
                . ' OR s.short_name LIKE :like)';
            $params = ['like' => '%' . $search . '%', 'exact' => $search];
        }

        $from = ' FROM service s LEFT JOIN network n ON n.id = s.network_id';
        $total = (int) $this->connection->fetchColumn('SELECT COUNT(*)' . $from . $where, $params);
        $limit = max(1, min($limit, self::PER_PAGE));

        $rows = $this->connection->fetchAll(
            'SELECT s.id, s.sid, s.pid, s.name, s.short_name, n.name AS network_name'
            . $from . $where . ' ORDER BY n.name ASC, s.name ASC LIMIT ' . $limit,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit, 'capped' => $total > $limit];
    }

    /**
     * The versions of one programme item, or versions whose programme matches
     * `$search`, for a broadcast's version field.
     *
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    public function searchVersions(string $search, ?int $programmeItemId, int $limit = self::PICKER_LIMIT): array
    {
        $where = [];
        $params = [];

        if ($programmeItemId !== null) {
            $where[] = 'v.programme_item_id = :item';
            $params['item'] = $programmeItemId;
        }

        $search = trim($search);
        if ($search !== '') {
            $where[] = '(c.title LIKE :like OR c.pid = :exact OR v.pid = :exact)';
            $params['like'] = '%' . $search . '%';
            $params['exact'] = $search;
        }

        $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from = ' FROM version v INNER JOIN core_entity c ON c.id = v.programme_item_id';
        $total = (int) $this->connection->fetchColumn('SELECT COUNT(*)' . $from . $clause, $params);
        $limit = max(1, min($limit, self::PER_PAGE));

        $rows = $this->connection->fetchAll(
            'SELECT v.id, v.pid, v.duration, c.id AS item_id, c.pid AS item_pid, c.title AS item_title,'
            . ' c.type AS item_type, c.ancestry'
            . $from . $clause . ' ORDER BY c.title ASC, v.id ASC LIMIT ' . $limit,
            $params
        );

        return [
            'rows' => $this->decorate($rows),
            'total' => $total,
            'limit' => $limit,
            'capped' => $total > $limit,
        ];
    }

    /**
     * A hierarchy label per row, from the `ancestry` column, in ONE query for
     * the whole set.
     *
     * `ancestry` is `45,43,9,` - the row's own id last. The label drops that
     * last id, since the row's own title is shown beside the path, and joins
     * what is left with a right angle bracket: `Bramble Hill > Series 2`.
     *
     * The alternative, a recursive walk per row, is N queries for a list
     * that exists to be typed at - and a picker that takes a second to
     * answer is a picker people stop typing into.
     *
     * @param array[] $rows
     * @return array[]
     */
    private function decorate(array $rows): array
    {
        $needed = [];
        foreach ($rows as $row) {
            foreach ($this->ancestryIds((string) ($row['ancestry'] ?? '')) as $id) {
                $needed[$id] = true;
            }
        }

        $titles = [];
        if ($needed !== []) {
            $found = $this->connection->fetchAll(
                'SELECT id, title FROM core_entity WHERE id IN (?)',
                [array_keys($needed)],
                [Connection::PARAM_INT_ARRAY]
            );
            foreach ($found as $one) {
                $titles[(int) $one['id']] = (string) $one['title'];
            }
        }

        foreach ($rows as $index => $row) {
            $ids = $this->ancestryIds((string) ($row['ancestry'] ?? ''));
            // The row's own id is the last element; the path is everything
            // above it.
            array_pop($ids);

            $path = [];
            foreach ($ids as $id) {
                if (isset($titles[$id])) {
                    $path[] = $titles[$id];
                }
            }

            $rows[$index]['path'] = implode(' > ', $path);
            $rows[$index]['typeLabel'] = self::ENTITY_TYPES[(string) ($row['type'] ?? '')]
                ?? (string) ($row['type'] ?? '');
        }

        return $rows;
    }

    /** @return int[] */
    private function ancestryIds(string $ancestry): array
    {
        $ids = [];
        foreach (explode(',', $ancestry) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int) $part;
            }
        }

        return $ids;
    }

    /**
     * Put `$preferIds` at the front, in the order given, keeping everything
     * else behind them in the order it arrived.
     *
     * @param array[] $rows
     * @param int[] $preferIds
     * @return array[]
     */
    private function floatToTop(array $rows, array $preferIds): array
    {
        if ($preferIds === []) {
            return $rows;
        }

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $front = [];
        foreach ($preferIds as $id) {
            if (isset($byId[(int) $id])) {
                $front[] = $byId[(int) $id];
                unset($byId[(int) $id]);
            }
        }

        return array_merge($front, array_values($byId));
    }

    /**
     * One table, a LIKE over some columns, an exact match on `pid`.
     *
     * @param string[] $searchColumns
     * @param string[] $selectColumns
     * @return array{rows: array[], total: int, limit: int, capped: bool}
     */
    private function searchSimple(
        string $table,
        array $searchColumns,
        array $selectColumns,
        string $search,
        int $limit,
        string $order
    ): array {
        $search = trim($search);
        $where = '';
        $params = [];

        if ($search !== '') {
            $tests = ['pid = :exact'];
            foreach ($searchColumns as $column) {
                $tests[] = $column . ' LIKE :like';
            }
            $where = ' WHERE (' . implode(' OR ', $tests) . ')';
            $params = ['like' => '%' . $search . '%', 'exact' => $search];
        }

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM ' . $table . $where,
            $params
        );
        $limit = max(1, min($limit, self::PER_PAGE));

        $rows = $this->connection->fetchAll(
            'SELECT ' . implode(', ', $selectColumns) . ' FROM ' . $table . $where
            . ' ORDER BY ' . $order . ' LIMIT ' . $limit,
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit, 'capped' => $total > $limit];
    }

    /** @return array<string, string> */
    public function serviceChoices(): array
    {
        $choices = [];
        $sql = 'SELECT s.id, s.sid, s.name, n.name AS network_name FROM service s'
            . ' LEFT JOIN network n ON n.id = s.network_id ORDER BY n.name, s.name';
        foreach ($this->connection->fetchAll($sql) as $row) {
            $choices[(string) $row['id']] = $row['network_name']
                ? sprintf('%s - %s (%s)', $row['network_name'], $row['name'], $row['sid'])
                : sprintf('%s (%s)', $row['name'], $row['sid']);
        }

        return $choices;
    }

    /** @return array<string, string> */
    public function networkChoices(): array
    {
        $choices = [];
        foreach ($this->connection->fetchAll('SELECT id, nid, name FROM network ORDER BY name') as $row) {
            $choices[(string) $row['id']] = sprintf('%s (%s)', $row['name'], $row['nid']);
        }

        return $choices;
    }

    /**
     * The channels the front of the site lists, in order.
     *
     * ========================= WHY MASTER BRANDS ==========================
     *
     * /programmes used to be the NETWORKS, grouped into four columns by
     * `network.type` - television, national, regional and local radio - with
     * each one linking to a schedule. That is a broadcaster's index: four
     * headings of which two were always empty here, and a page about
     * transmission rather than about programmes.
     *
     * It is now a list of MASTER BRANDS, which is the thing a programme
     * actually belongs to. A master brand is what commissions a programme,
     * it is what the page chrome takes its colour from, and it is what
     * somebody adding a programme chooses. "TV", "Radio" and "Podcasts" are
     * master brands here, and so is whatever an installation adds.
     *
     * ===================== `position` IS THE HIDE CONTROL =================
     *
     * `position IS NULL` means "not listed", which is the same mechanism
     * `network.position` already used for the old page and which Admin now
     * presents as "Show on the front of the site" with an order beside it -
     * so nobody has to learn that hiding a channel means clearing a sort
     * column. An installation that only publishes a podcast turns TV and
     * Radio off and the page lists one thing.
     *
     * @return array[] each: id, mid, name, pid, image_pid, service_id, service_pid, network_name
     */
    public function homepageMasterBrands(): array
    {
        $sql = 'SELECT m.id, m.mid, m.name, m.pid, m.position,'
            . ' i.pid AS image_pid,'
            . ' n.name AS network_name,'
            . ' ds.id AS service_id, ds.pid AS service_pid'
            . ' FROM master_brand m'
            . ' LEFT JOIN image i ON i.id = m.image_id'
            . ' LEFT JOIN network n ON n.id = m.network_id'
            . ' LEFT JOIN service ds ON ds.id = n.default_service_id'
            . ' WHERE m.position IS NOT NULL'
            . ' ORDER BY m.position ASC, m.name ASC';

        return $this->connection->fetchAll($sql);
    }

    /**
     * How many channels there are in total, listed or not.
     *
     * The front page needs this to tell the difference between "nothing has
     * been set up" and "everything has been hidden", which are two different
     * sentences.
     */
    public function masterBrandCount(): int
    {
        return (int) $this->connection->fetchColumn('SELECT COUNT(*) FROM master_brand');
    }

    /** @return array<string, string> */
    public function masterBrandChoices(): array
    {
        $choices = [];
        $sql = 'SELECT m.id, m.mid, m.name, n.name AS network_name FROM master_brand m'
            . ' LEFT JOIN network n ON n.id = m.network_id ORDER BY m.name';
        foreach ($this->connection->fetchAll($sql) as $row) {
            $choices[(string) $row['id']] = sprintf(
                '%s%s (%s)',
                $row['name'],
                $row['network_name'] ? ' - ' . $row['network_name'] : '',
                $row['mid']
            );
        }

        return $choices;
    }

    /** @return array<string, string> */
    public function imageChoices(): array
    {
        $choices = [];
        foreach ($this->connection->fetchAll('SELECT id, pid, title FROM image ORDER BY id DESC') as $row) {
            $choices[(string) $row['id']] = sprintf('%s (%s)', $row['title'], $row['pid']);
        }

        return $choices;
    }

    /** @return array<string, string> */
    public function contributorChoices(): array
    {
        $choices = [];
        $sql = 'SELECT id, pid, name, presentation_name FROM contributor ORDER BY name';
        foreach ($this->connection->fetchAll($sql) as $row) {
            $choices[(string) $row['id']] = sprintf(
                '%s (%s)',
                $row['presentation_name'] ?: $row['name'],
                $row['pid']
            );
        }

        return $choices;
    }

    /** @return array<string, string> */
    public function creditRoleChoices(): array
    {
        $choices = [];
        foreach ($this->connection->fetchAll('SELECT id, name FROM credit_role ORDER BY name') as $row) {
            $choices[(string) $row['id']] = (string) $row['name'];
        }

        return $choices;
    }

    /**
     * Versions, labelled by the programme item they belong to, for a
     * broadcast's "version" select.
     *
     * @return array<string, string>
     */
    public function versionChoices(?int $programmeItemId = null): array
    {
        $sql = 'SELECT v.id, v.pid, v.duration, c.title, c.pid AS item_pid, c.type'
            . ' FROM version v INNER JOIN core_entity c ON c.id = v.programme_item_id';
        $params = [];
        if ($programmeItemId !== null) {
            $sql .= ' WHERE v.programme_item_id = :item';
            $params['item'] = $programmeItemId;
        }
        $sql .= ' ORDER BY c.title, v.id';

        $choices = [];
        foreach ($this->connection->fetchAll($sql, $params) as $row) {
            $choices[(string) $row['id']] = sprintf(
                '%s - %s (%s)',
                $row['title'],
                $row['pid'],
                $row['duration'] ? $this->duration((int) $row['duration']) : 'no duration'
            );
        }

        return $choices;
    }

    /** @return array<int, array<string, mixed>> */
    public function versionsOf(int $programmeItemId): array
    {
        return $this->connection->fetchAll(
            'SELECT v.*, (SELECT COUNT(*) FROM broadcast b WHERE b.version_id = v.id) AS broadcast_count,'
            . ' (SELECT COUNT(*) FROM media m WHERE m.version_id = v.id) AS media_count'
            . ' FROM version v WHERE v.programme_item_id = :item ORDER BY v.id',
            ['item' => $programmeItemId]
        );
    }

    /**
     * @return array ['rows' => array[], 'total' => int]
     */
    public function broadcasts(string $search, int $page, ?int $programmeItemId = null): array
    {
        $where = [];
        $params = [];

        if ($programmeItemId !== null) {
            $where[] = 'b.programme_item_id = :item';
            $params['item'] = $programmeItemId;
        }
        if ($search !== '') {
            $where[] = '(c.title LIKE :search OR b.pid = :pid OR c.pid = :pid)';
            $params['search'] = '%' . $search . '%';
            $params['pid'] = $search;
        }

        $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from = ' FROM broadcast b'
            . ' LEFT JOIN core_entity c ON c.id = b.programme_item_id'
            . ' LEFT JOIN service s ON s.id = b.service_id';

        $total = (int) $this->connection->fetchColumn('SELECT COUNT(*)' . $from . $clause, $params);
        $offset = max(0, $page - 1) * self::PER_PAGE;

        $rows = $this->connection->fetchAll(
            'SELECT b.id, b.pid, b.start_at, b.end_at, b.duration, b.is_repeat, b.is_blanked, b.is_live,'
            . ' b.is_webcast, b.version_id, b.service_id, b.programme_item_id,'
            . ' c.title AS programme_title, c.pid AS programme_pid, s.name AS service_name, s.sid'
            . $from . $clause
            . ' ORDER BY b.start_at DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array ['rows' => array[], 'total' => int]
     */
    public function table(string $sql, string $countSql, array $params = [], int $page = 1): array
    {
        $total = (int) $this->connection->fetchColumn($countSql, $params);
        $offset = max(0, $page - 1) * self::PER_PAGE;

        return [
            'rows' => $this->connection->fetchAll(
                $sql . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
                $params
            ),
            'total' => $total,
        ];
    }

    /**
     * The numbers on the dashboard. One query, because an editor opening
     * /admin should not pay for twelve.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];
        foreach (array_keys(self::ENTITY_TYPES) as $type) {
            $counts[$type] = 0;
        }

        foreach ($this->connection->fetchAll('SELECT type, COUNT(*) AS n FROM core_entity GROUP BY type') as $row) {
            $counts[(string) $row['type']] = (int) $row['n'];
        }

        foreach (['version', 'broadcast', 'collapsed_broadcast', 'image', 'promotion',
            'contributor', 'contribution', 'network', 'service', 'master_brand', 'media', 'podcast'] as $table) {
            $counts[$table] = (int) $this->connection->fetchColumn('SELECT COUNT(*) FROM ' . $table);
        }

        return $counts;
    }

    private function duration(int $seconds): string
    {
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
