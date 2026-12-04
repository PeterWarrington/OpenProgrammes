<?php
declare(strict_types = 1);

namespace App\ExternalApi\Isite\Service;

use App\Admin\Editorial\DocumentReader;
use App\Admin\Editorial\DocumentStore;
use App\ExternalApi\Client\HttpApiClientFactory;
use App\ExternalApi\Isite\IsiteFeedResponseHandler;
use App\ExternalApi\Isite\IsiteResult;
use BBC\ProgrammesPagesService\Domain\Entity\Programme;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Articles, read from this application's own database.
 *
 * This is what `app.isite.article_service.class` points at. It replaces
 * ArticleFakeService, which answered every query with an empty result - which
 * is why /programmes/{pid}/articles and /programmes/articles/{key}/{slug}
 * both 404'd no matter what was in the catalogue.
 *
 * ===================== WHY IT EXTENDS THE HTTP SERVICE ====================
 *
 * The four controllers take `ArticleService` as an action argument, so the
 * service registered under that class name has to BE one. Extending it and
 * overriding every public method is how the swap happens without touching a
 * controller; the parent constructor is deliberately not called, because
 * nothing inherited is used and there is no HTTP client to build.
 *
 * The three HTTP constructor arguments are still declared, and still
 * optional, so that `config/services.yaml` needs no change beyond the one
 * `*.class` parameter: the existing `arguments:` block for this service id
 * keeps resolving, and pointing the parameter back at ArticleService or
 * ArticleFakeService restores the old behaviour with a one-line edit. They
 * are not stored and not used.
 *
 * ===================== WHAT THE PROMISES ARE FOR NOW =====================
 *
 * Nothing here is asynchronous, and the promises are not pretending
 * otherwise - they are the contract. `BaseController::resolvePromises()`
 * resolves a group of these together, and ShowController chains
 * `setChildrenOn()` for siblings and children into one resolve. A
 * FulfilledPromise around a completed query satisfies all of it and runs the
 * query at the obvious moment instead of a surprising one.
 */
class ArticleDbService extends ArticleService
{
    /** @var DocumentReader */
    private $documents;

    public function __construct(
        DocumentReader $documents,
        string $baseUrl = '',
        ?HttpApiClientFactory $clientFactory = null,
        ?IsiteFeedResponseHandler $responseHandler = null
    ) {
        // Deliberately not parent::__construct(): see the class docblock.
        $this->documents = $documents;
    }

    public function getByContentId(string $guid, bool $preview = false): PromiseInterface
    {
        return new FulfilledPromise(
            $this->documents->one(DocumentStore::TYPE_ARTICLE, $guid, $preview)
        );
    }

    /**
     * Every published article attached to a programme.
     *
     * The HTTP implementation returned an empty result unless the programme
     * carried a `project_space` option, because that option named the tenant
     * to query and there was no point asking without it. Here the documents
     * are attached by `parent_pid`, so that gate is gone: a programme with
     * articles has articles.
     *
     * Project space is still STORED on a document, and both Show controllers
     * still compare it with the parent programme's option (404 on a
     * mismatch), so Admin maintains the two together - see
     * App\Admin\Controller\DocumentController::syncProjectSpace().
     */
    public function getByProgramme(Programme $programme, int $page = 1, int $limit = 48): PromiseInterface
    {
        return new FulfilledPromise($this->documents->forProgramme(
            DocumentStore::TYPE_ARTICLE,
            (string) $programme->getPid(),
            false,
            $page,
            $limit
        ));
    }

    /**
     * @param array $objects
     * @param string|null $project unused: children are found by foreign key,
     *        not by tenant. Nullable because
     *        App\Controller\Profiles\IndexController passes a programme's
     *        `project_space` option straight through and that option can be
     *        unset; a widened parameter type is legal on an override and
     *        costs nothing, where a TypeError here would be a 500 on a real
     *        page.
     */
    public function setChildrenOn(
        array $objects,
        ?string $project = null,
        int $page = 1,
        int $limit = 48
    ): PromiseInterface {
        return new FulfilledPromise(
            $this->documents->setChildrenOn($objects, false, $page, $limit)
        );
    }

    /**
     * @param array $responses
     * @return IsiteResult[]
     */
    public function parseResponses(array $responses): array
    {
        return [];
    }

    /** @param array $responses */
    public function parseResponse(array $responses): IsiteResult
    {
        return new IsiteResult(1, 1, 0, []);
    }
}
