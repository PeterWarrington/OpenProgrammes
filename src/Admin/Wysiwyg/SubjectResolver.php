<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

use App\Admin\Editorial\DocumentStore;
use App\Controller\Helpers\IsiteKeyHelper;
use Doctrine\DBAL\Connection;

/**
 * A matched public route and its parameters -> "what is this page about?"
 *
 * This is the one place that knows a pid is not a row id and that an article
 * `key` is a GUID in base 30. That knowledge has to live somewhere and the
 * right somewhere is behind the editing surface, so that no template and no
 * line of JavaScript handles either. The editing attributes carry
 * `document:1` and `programme:42`; the words "pid", "content id", "guid" and
 * "core entity" appear nowhere a person using the editor can see them.
 *
 * A subject that cannot be resolved comes back null, and the caller refuses
 * the page with a sentence saying why rather than rendering an editing
 * toolbar wired to nothing.
 */
class SubjectResolver
{
    /** @var Connection */
    private $connection;

    /** @var DocumentStore */
    private $documents;

    /** @var IsiteKeyHelper */
    private $keys;

    public function __construct(Connection $connection, DocumentStore $documents, IsiteKeyHelper $keys)
    {
        $this->connection = $connection;
        $this->documents = $documents;
        $this->keys = $keys;
    }

    /**
     * The programme whose NAVIGATION STRIP this page sits under.
     *
     * The masthead nav belongs to the top-level programme, not to the page -
     * an episode, a clip and a feature about a brand all hang off the same
     * strip. So the navigation panel has to be told which programme it is
     * editing, or it writes to "every programme" and a link belonging to one
     * brand turns up on all of them. (It did. That is why this method
     * exists.)
     *
     * @return array{pid: string, title: string}
     */
    public function navProgramme(string $route, array $parameters): array
    {
        $surface = SurfaceRegistry::get($route);
        if ($surface === null) {
            return ['pid' => '', 'title' => ''];
        }

        $pid = '';
        if ($surface['kind'] === 'programme' || $surface['kind'] === 'gallery') {
            $pid = (string) ($parameters['pid'] ?? '');
        } elseif ($surface['kind'] === 'document') {
            $key = (string) ($parameters['key'] ?? '');
            if ($key !== '' && !$this->keys->isKeyAGuid($key)) {
                $type = $route === 'programme_profile'
                    ? DocumentStore::TYPE_PROFILE
                    : DocumentStore::TYPE_ARTICLE;
                $document = $this->documents->findByContentId(
                    $type,
                    $this->keys->convertKeyToGuid($key),
                    true
                );
                $pid = $document === null ? '' : (string) ($document['parent_pid'] ?? '');
            }
        }

        if ($pid === '') {
            return ['pid' => '', 'title' => ''];
        }

        // Up to the top-level programme. `tleo_id` is one of the denormalised
        // columns App\Admin\Denormalisation\Denormaliser maintains, which is
        // why this is one join and not a recursive walk.
        $row = $this->connection->fetchAssoc(
            'SELECT t.pid, t.title FROM core_entity e'
            . ' LEFT JOIN core_entity t ON t.id = e.tleo_id'
            . ' WHERE e.pid = :pid',
            ['pid' => $pid]
        );

        if (!is_array($row) || $row['pid'] === null) {
            return ['pid' => '', 'title' => ''];
        }

        return ['pid' => (string) $row['pid'], 'title' => (string) $row['title']];
    }

    /**
     * @param array<string, mixed> $parameters the matched route parameters
     * @return array{kind: string, id: string, title: string, advanced: array{route: string, params: array}|null}|null
     */
    public function resolve(string $route, array $parameters): ?array
    {
        $surface = SurfaceRegistry::get($route);
        if ($surface === null) {
            return null;
        }

        switch ($surface['kind']) {
            case 'document':
                return $this->document($route, (string) ($parameters['key'] ?? ''));
            case 'programme':
            case 'gallery':
                return $this->coreEntity($surface['kind'], (string) ($parameters['pid'] ?? ''));
            case 'schedule':
                return $this->service((string) ($parameters['pid'] ?? ''));
            case 'site':
                return ['kind' => 'site', 'id' => 'site', 'title' => $surface['label'], 'advanced' => null];
        }

        return null;
    }

    /**
     * @return array{kind: string, id: string, title: string, advanced: array{route: string, params: array}|null}|null
     */
    private function document(string $route, string $key): ?array
    {
        if ($key === '' || $this->keys->isKeyAGuid($key)) {
            // A GUID in the URL is the public controller's redirect case; the
            // editing surface follows the same rule and only ever works on
            // the canonical address.
            return null;
        }

        $type = $route === 'programme_profile' ? DocumentStore::TYPE_PROFILE : DocumentStore::TYPE_ARTICLE;

        // TRUE: the editing surface sees drafts. That is the whole of the
        // publishing workflow arriving here - IsiteService::getByContentId()
        // takes the same flag, and the page the editor renders is the page a
        // reader will get the moment it is published.
        $document = $this->documents->findByContentId($type, $this->keys->convertKeyToGuid($key), true);
        if ($document === null) {
            return null;
        }

        return [
            'kind' => 'document',
            'id' => (string) (int) $document['id'],
            'title' => (string) $document['title'],
            'advanced' => ['route' => 'admin_document_edit', 'params' => ['id' => (int) $document['id']]],
        ];
    }

    /**
     * @return array{kind: string, id: string, title: string, advanced: array{route: string, params: array}|null}|null
     */
    private function coreEntity(string $kind, string $pid): ?array
    {
        if ($pid === '') {
            return null;
        }

        $row = $this->connection->fetchAssoc(
            'SELECT id, title FROM core_entity WHERE pid = :pid',
            ['pid' => $pid]
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'kind' => $kind,
            'id' => (string) (int) $row['id'],
            'title' => (string) $row['title'],
            // "All settings": the entity form, which is still the only route
            // to versions, broadcasts, media, the embargo flag and the
            // podcast feed's metadata. NOT `admin_programme_edit` - that
            // address now opens this very surface, and pointing the button on
            // it back at itself would be a loop.
            'advanced' => ['route' => 'admin_programme_settings', 'params' => ['id' => (int) $row['id']]],
        ];
    }

    /**
     * @return array{kind: string, id: string, title: string, advanced: array{route: string, params: array}|null}|null
     */
    private function service(string $pid): ?array
    {
        if ($pid === '') {
            return null;
        }

        $row = $this->connection->fetchAssoc(
            'SELECT id, name FROM service WHERE pid = :pid',
            ['pid' => $pid]
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'kind' => 'schedule',
            'id' => (string) (int) $row['id'],
            'title' => (string) $row['name'],
            'advanced' => ['route' => 'admin_services', 'params' => []],
        ];
    }
}
