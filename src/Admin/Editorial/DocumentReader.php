<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use App\ExternalApi\Isite\Domain\BaseIsiteObject;
use App\ExternalApi\Isite\IsiteResult;
use Doctrine\DBAL\DBALException;
use Psr\Log\LoggerInterface;

/**
 * The read side the two public services are built on.
 *
 * Everything that both App\ExternalApi\Isite\Service\ArticleDbService and
 * ProfileDbService need, in a collaborator rather than a shared base class,
 * because those two already have a base class (IsiteService, whose promise
 * contract they exist to satisfy) and cannot have another.
 *
 * Each method returns a plain IsiteResult. The services wrap it in a
 * FulfilledPromise, which is all the promise contract requires here: the
 * reason the interface is asynchronous at all is that it used to make HTTP
 * requests, and several controllers resolve a group of them together
 * (BaseController::resolvePromises). A database query inside a
 * FulfilledPromise keeps every one of those call sites working unchanged
 * while doing the work immediately.
 */
class DocumentReader
{
    /** @var DocumentStore */
    private $store;

    /** @var DocumentFactory */
    private $factory;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(DocumentStore $store, DocumentFactory $factory, LoggerInterface $logger)
    {
        $this->store = $store;
        $this->factory = $factory;
        $this->logger = $logger;
    }

    public function store(): DocumentStore
    {
        return $this->store;
    }

    public function factory(): DocumentFactory
    {
        return $this->factory;
    }

    /**
     * One document by its content id (GUID).
     *
     * `$includeDrafts` is the `$preview` flag. False - the public case - sees
     * published documents only, so a draft is a 404 on the live URL and a
     * page on the same URL with `?preview=true`.
     */
    public function one(string $type, string $contentId, bool $includeDrafts): IsiteResult
    {
        try {
            $row = $this->store->findByContentId($type, $contentId, $includeDrafts);
        } catch (DBALException $e) {
            return $this->withoutTables('one', $e);
        }

        if ($row === null) {
            return new IsiteResult(1, 1, 0, []);
        }

        return new IsiteResult(1, 1, 1, [$this->factory->full($row, $includeDrafts)]);
    }

    /**
     * One PUBLISHED document as the summary model a list or card uses, or
     * null when it is not there or not published - the front page's chosen
     * featured article, which falls back to automatic rather than failing
     * when the article has since been unpublished or deleted.
     *
     * @return mixed|null
     */
    public function publishedSummary(string $type, string $contentId)
    {
        try {
            $row = $this->store->findByContentId($type, $contentId, false);
        } catch (DBALException $e) {
            return null;
        }

        return $row === null ? null : $this->factory->summary($row);
    }

    /** The documents of one type attached to one programme. */
    public function forProgramme(
        string $type,
        string $parentPid,
        bool $includeDrafts,
        int $page,
        int $limit
    ): IsiteResult {
        try {
            $result = $this->store->listForProgramme($type, $parentPid, $includeDrafts, $page, $limit);
        } catch (DBALException $e) {
            return $this->withoutTables('forProgramme', $e);
        }

        $models = [];
        foreach ($result['rows'] as $row) {
            $models[] = $this->factory->summary($row);
        }

        return new IsiteResult($page, $limit, $result['total'], $models);
    }

    /**
     * Published documents of one type across the whole site, newest first,
     * as the same summary models forProgramme() gives - so the site-wide
     * features index renders them with the ordinary article card.
     */
    public function latestPublished(string $type, int $page, int $limit): IsiteResult
    {
        try {
            $result = $this->store->listPublished($type, $page, $limit);
        } catch (DBALException $e) {
            return $this->withoutTables('latestPublished', $e);
        }

        $models = [];
        foreach ($result['rows'] as $row) {
            $models[] = $this->factory->summary($row);
        }

        return new IsiteResult($page, $limit, $result['total'], $models);
    }

    /**
     * An empty result when the editorial tables are not there.
     *
     * This is the same decision as
     * DocumentStore::publishedCountsForProgramme(), applied to the read path,
     * and it was learned the hard way: a database that had not had
     * migrations/Version20261109190000 applied turned EVERY public programme
     * page into a 500 - a `TableNotFoundException` thrown out of a controller
     * - rather than the four editorial routes answering "nothing here".
     *
     * These two methods are what the whole public read path goes through, so
     * this is the right place for it: one catch each rather than one per
     * query, and the services above stay free of error handling.
     *
     * It is logged at error level, because a missing table IS a broken
     * deployment and the log is where that belongs; it is just not a reason
     * to take the site down. A query error that is NOT a missing table lands
     * here too and is reported the same way, which is the conservative
     * choice: there is no public page where failing to find editorial content
     * is worth a 500.
     */
    private function withoutTables(string $method, DBALException $exception): IsiteResult
    {
        $this->logger->error(sprintf(
            'Editorial pages could not be read (DocumentReader::%s): %s. The public page was '
            . 'rendered without them. If this says a table does not exist, run '
            . 'bin/console doctrine:migrations:migrate.',
            $method,
            $exception->getMessage()
        ));

        return new IsiteResult(1, 1, 0, []);
    }

    /**
     * Set children and child counts on a list of documents, and return one
     * IsiteResult per document in the same order.
     *
     * Both halves matter. The controllers use the return value for the
     * paginator and the TEMPLATES use the objects' own setChildren() state,
     * so a reader that did only one of the two produces either a page with no
     * list or a list with no pagination.
     *
     * @param BaseIsiteObject[] $objects
     * @param int[]|null $perObjectLimit file id => limit, for the group-size
     *                                   rule in setGroupChildrenOn
     * @return IsiteResult[]
     */
    public function setChildrenOn(
        array $objects,
        bool $includeDrafts,
        int $page,
        int $limit,
        ?array $perObjectLimit = null
    ): array {
        if (!$objects) {
            return [];
        }

        $fileIds = [];
        foreach ($objects as $object) {
            $fileIds[] = $object->getFileId();
        }

        // The widest limit asked for, fetched once; each object is then given
        // the slice its own limit allows. A query per object is what the HTTP
        // implementation did because each one was a separate URL.
        $fetchLimit = $limit;
        if ($perObjectLimit) {
            $fetchLimit = max($limit, max($perObjectLimit));
        }

        $children = $this->store->childrenOfFileIds($fileIds, $includeDrafts, $page, $fetchLimit);

        $results = [];
        foreach ($objects as $object) {
            $fileId = $object->getFileId();
            $found = $children[$fileId] ?? ['rows' => [], 'total' => 0];
            $objectLimit = $perObjectLimit[$fileId] ?? $limit;

            $models = [];
            foreach (array_slice($found['rows'], 0, $objectLimit) as $row) {
                $models[] = $this->factory->summary($row);
            }

            $object->setChildren($models);
            $object->setChildCount($found['total']);

            $results[] = new IsiteResult($page, $objectLimit, $found['total'], $models);
        }

        return $results;
    }
}
