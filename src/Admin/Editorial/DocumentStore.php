<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use InvalidArgumentException;

/**
 * Every read and write of the four editorial tables, in one place.
 *
 * Plain DBAL, like App\Admin\Catalogue\CatalogueQueries and for the same
 * reasons: these are app-owned tables with no vendor entity to map, nothing
 * here needs identity-mapped objects, and the rows go straight out as JSON or
 * straight into a domain object. The one app-owned ORM entity in this
 * application (App\Media\Entity\Media) exists because the media store has to
 * participate in the same flush as a Version; a document does not.
 *
 * Reads are uncached ON PURPOSE. The public read path for a document is one
 * indexed row plus its blocks, and Admin must see its own writes immediately;
 * the pages-service cache in front of the programme entities a block
 * references is where the caching that matters already is.
 *
 * `$includeDrafts` is the `$preview` flag from
 * `IsiteService::getByContentId($guid, $preview)` arriving here as a WHERE
 * clause, which is the whole of the publishing workflow. Note which way round
 * it is: FALSE is the restrictive case. A method that forgets to pass it shows
 * drafts to the public, so the parameter is required rather than defaulted
 * everywhere it appears.
 */
class DocumentStore
{
    public const TYPE_ARTICLE = 'article';
    public const TYPE_PROFILE = 'profile';

    public const STATE_DRAFT = 'draft';
    public const STATE_PUBLISHED = 'published';

    public const SLOT_PRIMARY = 'primary';
    public const SLOT_SECONDARY = 'secondary';
    /** A profile's single onward-journey block, which is a block like any other. */
    public const SLOT_ONWARD = 'onward';

    private const DOCUMENT_COLUMNS = 'id, parent_id, type, content_id, file_id, project_space,'
        . ' parent_pid, title, profile_type, short_synopsis, long_synopsis, tagline, branding_id,'
        . ' image_pid, portrait_image_pid, group_size, site_key, position, state, published_at,'
        . ' created_at, updated_at';

    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    // ===================================================================
    // Reads
    // ===================================================================

    /** @return array<string, mixed>|null */
    public function findByContentId(string $type, string $contentId, bool $includeDrafts): ?array
    {
        $sql = 'SELECT ' . self::DOCUMENT_COLUMNS . ' FROM admin_document'
            . ' WHERE type = :type AND content_id = :contentId';
        if (!$includeDrafts) {
            $sql .= ' AND state = :state';
        }

        $params = ['type' => $type, 'contentId' => $contentId];
        if (!$includeDrafts) {
            $params['state'] = self::STATE_PUBLISHED;
        }

        $row = $this->connection->fetchAssoc($sql, $params);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->connection->fetchAssoc(
            'SELECT ' . self::DOCUMENT_COLUMNS . ' FROM admin_document WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * The documents of one type attached to one programme pid.
     *
     * Ordered by `position` then `title`, which is the order the upstream
     * feed sorted by and therefore the order the listing templates were built
     * for.
     *
     * @return array ['rows' => array[], 'total' => int]
     */
    public function listForProgramme(
        string $type,
        string $parentPid,
        bool $includeDrafts,
        int $page = 1,
        int $limit = 48
    ): array {
        $where = 'type = :type AND parent_pid = :parentPid';
        $params = ['type' => $type, 'parentPid' => $parentPid];
        if (!$includeDrafts) {
            $where .= ' AND state = :state';
            $params['state'] = self::STATE_PUBLISHED;
        }

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM admin_document WHERE ' . $where,
            $params
        );

        $offset = max(0, $page - 1) * $limit;
        $rows = $this->connection->fetchAll(
            'SELECT ' . self::DOCUMENT_COLUMNS . ' FROM admin_document WHERE ' . $where
            . ' ORDER BY position ASC, title ASC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Every PUBLISHED document of one type, across the whole site, newest
     * first: the features index at /programmes/articles and the front page.
     *
     * Newest is `published_at`, the moment an editor pressed publish, falling
     * back to `updated_at` for rows imported without one; `id` breaks ties so
     * a page boundary is stable. Drafts are never listed - unlike
     * listForProgramme() there is no preview audience for a site-wide index.
     *
     * @return array ['rows' => array[], 'total' => int]
     */
    public function listPublished(string $type, int $page = 1, int $limit = 48): array
    {
        $params = ['type' => $type, 'state' => self::STATE_PUBLISHED];
        $where = 'type = :type AND state = :state';

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM admin_document WHERE ' . $where,
            $params
        );

        $limit = max(1, $limit);
        $offset = max(0, $page - 1) * $limit;
        $rows = $this->connection->fetchAll(
            'SELECT ' . self::DOCUMENT_COLUMNS . ' FROM admin_document WHERE ' . $where
            . ' ORDER BY COALESCE(published_at, updated_at) DESC, id DESC'
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * How many published documents of each type a programme has.
     *
     * One query over an index, for the programme navigation: the chrome
     * renders on every page and the branding resolver cannot afford to ask
     * anything expensive. This is the "cheap availability signal" the branding
     * wave asked the editorial rebuild for; before it, the only way to answer
     * "does this programme have articles" was an outbound HTTP request per
     * page.
     *
     * @return array{article: int, profile: int}
     */
    public function publishedCountsForProgramme(string $parentPid): array
    {
        $counts = ['article' => 0, 'profile' => 0];

        try {
            $rows = $this->connection->fetchAll(
                'SELECT type, COUNT(*) AS total FROM admin_document'
                . ' WHERE parent_pid = :parentPid AND state = :state GROUP BY type',
                ['parentPid' => $parentPid, 'state' => self::STATE_PUBLISHED]
            );
        } catch (DBALException $e) {
            // This one query runs on EVERY public page, from the navigation in
            // the page chrome. A database that has not had
            // migrations/Version20261109190000 applied - a fixture database
            // built by schema:create from the vendor entities, a half-migrated
            // deployment - has no admin_document table, and a missing
            // editorial table must not turn every programme page into a 500.
            // "No pages" is the right answer in that case and it is also the
            // true one.
            return $counts;
        }

        foreach ($rows as $row) {
            $counts[(string) $row['type']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Children of a set of documents, by their file ids.
     *
     * This is what `setChildrenOn()` and `setGroupChildrenOn()` need: the
     * domain objects passed to those methods carry file ids, not database
     * ids, so the lookup starts there.
     *
     * @param string[] $fileIds
     * @return array keyed by file id; each value is ['rows' => array[], 'total' => int]
     */
    public function childrenOfFileIds(
        array $fileIds,
        bool $includeDrafts,
        int $page = 1,
        int $limit = 48
    ): array {
        $results = [];
        foreach ($fileIds as $fileId) {
            $results[$fileId] = ['rows' => [], 'total' => 0];
        }

        $fileIds = array_values(array_filter($fileIds, function ($fileId): bool {
            return is_string($fileId) && $fileId !== '';
        }));
        if (!$fileIds) {
            return $results;
        }

        $parents = $this->connection->fetchAll(
            'SELECT id, file_id FROM admin_document WHERE file_id IN (?)',
            [$fileIds],
            [Connection::PARAM_STR_ARRAY]
        );
        if (!$parents) {
            return $results;
        }

        $fileIdById = [];
        foreach ($parents as $parent) {
            $fileIdById[(int) $parent['id']] = (string) $parent['file_id'];
        }

        $where = 'parent_id IN (?)';
        $params = [array_keys($fileIdById)];
        $types = [Connection::PARAM_INT_ARRAY];
        if (!$includeDrafts) {
            $where .= ' AND state = ?';
            $params[] = self::STATE_PUBLISHED;
            $types[] = null;
        }

        foreach (
            $this->connection->fetchAll(
                'SELECT parent_id, COUNT(*) AS total FROM admin_document WHERE ' . $where
                . ' GROUP BY parent_id',
                $params,
                $types
            ) as $row
        ) {
            $fileId = $fileIdById[(int) $row['parent_id']] ?? null;
            if ($fileId !== null) {
                $results[$fileId]['total'] = (int) $row['total'];
            }
        }

        // One query for the whole set, then sliced in PHP. The page size is
        // 48 and the number of parents is the number of blocks on a page, so
        // the alternative - a query per parent, which is what the HTTP
        // implementation did - buys nothing and costs a round trip each.
        $offset = max(0, $page - 1) * $limit;
        $children = $this->connection->fetchAll(
            'SELECT ' . self::DOCUMENT_COLUMNS . ' FROM admin_document WHERE ' . $where
            . ' ORDER BY parent_id ASC, position ASC, title ASC',
            $params,
            $types
        );

        $byParent = [];
        foreach ($children as $child) {
            $byParent[(int) $child['parent_id']][] = $child;
        }

        foreach ($byParent as $parentId => $rows) {
            $fileId = $fileIdById[$parentId] ?? null;
            if ($fileId === null) {
                continue;
            }
            $results[$fileId]['rows'] = array_slice($rows, $offset, $limit);
        }

        return $results;
    }

    /**
     * A document's ancestors, nearest first.
     *
     * Bounded rather than recursive-with-hope: a profile hierarchy is a group
     * and its members, so four levels is already more than the model has, and
     * a cycle introduced by a bad write must not spin a web request.
     *
     * @return array[]
     */
    public function ancestorsOf(?int $parentId, int $maxDepth = 4): array
    {
        $ancestors = [];
        $seen = [];

        while ($parentId !== null && count($ancestors) < $maxDepth && !isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $row = $this->find($parentId);
            if ($row === null) {
                break;
            }
            $ancestors[] = $row;
            $parentId = $row['parent_id'] === null ? null : (int) $row['parent_id'];
        }

        return $ancestors;
    }

    /** @return array[] */
    public function rowGroupsOf(int $documentId): array
    {
        return $this->connection->fetchAll(
            'SELECT id, position FROM admin_document_row_group WHERE document_id = :id'
            . ' ORDER BY position ASC, id ASC',
            ['id' => $documentId]
        );
    }

    /** @return array[] */
    public function blocksOf(int $documentId): array
    {
        return $this->connection->fetchAll(
            'SELECT id, row_group_id, slot, position, block_type, payload'
            . ' FROM admin_document_block WHERE document_id = :id'
            . ' ORDER BY position ASC, id ASC',
            ['id' => $documentId]
        );
    }

    /** @return array[] */
    public function keyFactsOf(int $documentId): array
    {
        return $this->connection->fetchAll(
            'SELECT id, position, title, answer, url FROM admin_key_fact WHERE document_id = :id'
            . ' ORDER BY position ASC, id ASC',
            ['id' => $documentId]
        );
    }

    /**
     * The admin list: every document, newest first, with the parent
     * programme's title resolved and the block count.
     *
     * @return array ['rows' => array[], 'total' => int]
     */
    public function adminList(?string $type, string $search, int $page, int $perPage = 50): array
    {
        $where = ['1 = 1'];
        $params = [];

        if ($type !== null && $type !== '') {
            $where[] = 'd.type = :type';
            $params['type'] = $type;
        }
        if ($search !== '') {
            $where[] = '(d.title LIKE :search OR d.parent_pid LIKE :search OR d.content_id LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        $clause = implode(' AND ', $where);

        $total = (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM admin_document d WHERE ' . $clause,
            $params
        );

        $offset = max(0, $page - 1) * $perPage;
        $rows = $this->connection->fetchAll(
            'SELECT d.id, d.type, d.title, d.content_id, d.state, d.parent_pid, d.profile_type,'
            . ' d.position, d.updated_at, d.project_space,'
            . ' ce.title AS programme_title, ce.id AS programme_id,'
            . ' (SELECT COUNT(*) FROM admin_document_block b WHERE b.document_id = d.id) AS block_count'
            . ' FROM admin_document d'
            . ' LEFT JOIN core_entity ce ON ce.pid = d.parent_pid'
            . ' WHERE ' . $clause
            . ' ORDER BY d.updated_at DESC, d.id DESC'
            . ' LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Documents that can be a parent of this one: profiles only, since an
     * article has no hierarchy, and never itself.
     *
     * @return array<string, string> id => label
     */
    public function parentChoices(string $type, ?int $excludeId): array
    {
        if ($type !== self::TYPE_PROFILE) {
            return [];
        }

        $sql = 'SELECT id, title, profile_type FROM admin_document'
            . ' WHERE type = :type AND profile_type = :group';
        $params = ['type' => self::TYPE_PROFILE, 'group' => 'group'];

        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeId;
        }

        $choices = [];
        foreach ($this->connection->fetchAll($sql . ' ORDER BY title', $params) as $row) {
            $choices[(string) $row['id']] = (string) $row['title'] . ' (group)';
        }

        return $choices;
    }

    // ===================================================================
    // Writes
    // ===================================================================

    /**
     * @param array<string, mixed> $values
     * @return int the new document's id
     */
    public function insertDocument(array $values): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $values += [
            'state' => self::STATE_DRAFT,
            'position' => 0,
            'branding_id' => '',
            'image_pid' => '',
            'project_space' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->connection->insert('admin_document', $values);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $values */
    public function updateDocument(int $id, array $values): void
    {
        $values['updated_at'] = gmdate('Y-m-d H:i:s');

        $this->connection->update('admin_document', $values, ['id' => $id]);
    }

    public function deleteDocument(int $id): void
    {
        // Row groups, blocks and key facts go with it by foreign key; a child
        // profile is orphaned rather than deleted (ON DELETE SET NULL).
        $this->connection->delete('admin_document', ['id' => $id]);
    }

    public function setState(int $id, string $state): void
    {
        $this->updateDocument($id, [
            'state' => $state,
            'published_at' => $state === self::STATE_PUBLISHED ? gmdate('Y-m-d H:i:s') : null,
        ]);
    }

    public function insertRowGroup(int $documentId, int $position): int
    {
        $this->connection->insert('admin_document_row_group', [
            'document_id' => $documentId,
            'position' => $position,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function deleteRowGroup(int $id): void
    {
        $this->connection->delete('admin_document_row_group', ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function insertBlock(
        int $documentId,
        ?int $rowGroupId,
        string $slot,
        int $position,
        string $blockType,
        array $payload
    ): int {
        $this->connection->insert('admin_document_block', [
            'document_id' => $documentId,
            'row_group_id' => $rowGroupId,
            'slot' => $slot,
            'position' => $position,
            'block_type' => $blockType,
            'payload' => $this->encode($payload),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $payload */
    public function updateBlock(int $id, array $payload): void
    {
        $this->connection->update(
            'admin_document_block',
            ['payload' => $this->encode($payload)],
            ['id' => $id]
        );
    }

    public function moveBlock(int $id, ?int $rowGroupId, string $slot, int $position): void
    {
        $this->connection->update(
            'admin_document_block',
            ['row_group_id' => $rowGroupId, 'slot' => $slot, 'position' => $position],
            ['id' => $id]
        );
    }

    public function deleteBlock(int $id): void
    {
        $this->connection->delete('admin_document_block', ['id' => $id]);
    }

    /** @return array<string, mixed>|null */
    public function findBlock(int $id): ?array
    {
        $row = $this->connection->fetchAssoc(
            'SELECT id, document_id, row_group_id, slot, position, block_type, payload'
            . ' FROM admin_document_block WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Replace a document's key facts wholesale.
     *
     * Delete-and-reinsert rather than a diff: there are at most a handful,
     * they have no identity anything else refers to, and a diff would be more
     * code than the thing it optimises.
     *
     * @param array[] $facts each: ['title' => string, 'answer' => string, 'url' => ?string]
     *
     * @throws InvalidArgumentException if a fact's address is not one this
     *                                  application will put in an href
     */
    public function replaceKeyFacts(int $documentId, array $facts): void
    {
        foreach ($facts as $fact) {
            self::assertKeyFactUrl(trim((string) ($fact['url'] ?? '')));
        }

        $this->connection->delete('admin_key_fact', ['document_id' => $documentId]);

        $position = 0;
        foreach ($facts as $fact) {
            $title = trim((string) ($fact['title'] ?? ''));
            $answer = trim((string) ($fact['answer'] ?? ''));
            if ($title === '' && $answer === '') {
                continue;
            }
            $url = trim((string) ($fact['url'] ?? ''));

            $this->connection->insert('admin_key_fact', [
                'document_id' => $documentId,
                'position' => $position++,
                'title' => $title,
                'answer' => $answer,
                'url' => $url === '' ? null : $url,
            ]);
        }
    }

    /**
     * IS THIS AN ADDRESS WE WILL PUT IN AN href?
     *
     * A key fact's answer is rendered as a link when it has an address
     * (templates/profiles/individual.html.twig:
     * `<a href="{{ fact.getUrl() }}">`). Twig escapes the attribute, which
     * stops the quoting being broken out of and does NOTHING about the
     * SCHEME: `javascript:` survives escaping intact and runs on click. The
     * address arrived from a form and from a JSON endpoint and neither
     * checked it, so this was a stored script-injection on a public page,
     * reachable by anybody who can edit a profile.
     *
     * Allowed: nothing at all, a site-relative path (`/programmes/...`), or
     * http / https. Anything else is REFUSED and said out loud rather than
     * quietly blanked - a field that discards what was typed into it with no
     * explanation is the fault this project keeps finding.
     *
     * `//example.org` is refused too: it is protocol-relative, which is a
     * third-party address written to look like a path.
     *
     * Validated HERE, in the store, because it is the one method both the
     * form screen (App\Admin\Controller\DocumentController) and the editing
     * surface (App\Admin\Controller\Api\EditorApiController) write through.
     */
    public static function assertKeyFactUrl(string $url): void
    {
        if ($url === '') {
            return;
        }

        if (strpos($url, '//') === 0) {
            throw new InvalidArgumentException(sprintf(
                'The address "%s" starts with // which means another site over whatever protocol '
                . 'this page used. Write it out in full, starting http:// or https://.',
                $url
            ));
        }

        if (strpos($url, '/') === 0) {
            return;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === 'http' || $scheme === 'https') {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'The address "%s" is not one a link can point at. Use a path beginning with / for '
            . 'somewhere on this site, or a full address beginning http:// or https://.',
            $url
        ));
    }

    /**
     * The next free position in a slot, so a new block lands at the end.
     */
    public function nextBlockPosition(int $documentId, ?int $rowGroupId, string $slot): int
    {
        $sql = 'SELECT MAX(position) FROM admin_document_block WHERE document_id = :documentId'
            . ' AND slot = :slot AND row_group_id ' . ($rowGroupId === null ? 'IS NULL' : '= :rowGroupId');
        $params = ['documentId' => $documentId, 'slot' => $slot];
        if ($rowGroupId !== null) {
            $params['rowGroupId'] = $rowGroupId;
        }

        $max = $this->connection->fetchColumn($sql, $params);

        return $max === null || $max === false ? 0 : ((int) $max) + 1;
    }

    public function nextRowGroupPosition(int $documentId): int
    {
        $max = $this->connection->fetchColumn(
            'SELECT MAX(position) FROM admin_document_row_group WHERE document_id = :id',
            ['id' => $documentId]
        );

        return $max === null || $max === false ? 0 : ((int) $max) + 1;
    }

    public function contentIdExists(string $contentId): bool
    {
        return (bool) $this->connection->fetchColumn(
            'SELECT 1 FROM admin_document WHERE content_id = :contentId',
            ['contentId' => $contentId]
        );
    }

    // ===================================================================

    /** @param array<string, mixed> $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{}' : $json;
    }

    /**
     * @param mixed $payload
     * @return array<string, mixed>
     */
    public static function decode($payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }
        if (!is_string($payload) || $payload === '') {
            return [];
        }

        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : [];
    }
}
