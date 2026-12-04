<?php
declare(strict_types = 1);

namespace App\ExternalApi\Isite\Service;

use App\Admin\Editorial\DocumentReader;
use App\Admin\Editorial\DocumentStore;
use App\ExternalApi\Client\HttpApiClientFactory;
use App\ExternalApi\Isite\Domain\Profile;
use App\ExternalApi\Isite\IsiteFeedResponseHandler;
use App\ExternalApi\Isite\IsiteResult;
use BBC\ProgrammesPagesService\Domain\Entity\Programme;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Profiles, read from this application's own database.
 *
 * What `app.isite.profile_service.class` points at, replacing
 * ProfileFakeService. See App\ExternalApi\Isite\Service\ArticleDbService for
 * why it extends the HTTP service, why the parent constructor is not called
 * and why the three HTTP arguments are still declared - it is the same
 * arrangement, and this class adds the one method the profile service has
 * that the article service does not.
 */
class ProfileDbService extends ProfileService
{
    /** @var DocumentReader */
    private $documents;

    public function __construct(
        DocumentReader $documents,
        string $baseUrl = '',
        ?HttpApiClientFactory $clientFactory = null,
        ?IsiteFeedResponseHandler $responseHandler = null
    ) {
        // Deliberately not parent::__construct(): see ArticleDbService.
        $this->documents = $documents;
    }

    public function getByContentId(string $guid, bool $preview = false): PromiseInterface
    {
        return new FulfilledPromise(
            $this->documents->one(DocumentStore::TYPE_PROFILE, $guid, $preview)
        );
    }

    public function getByProgramme(Programme $programme, int $page = 1, int $limit = 48): PromiseInterface
    {
        return new FulfilledPromise($this->documents->forProgramme(
            DocumentStore::TYPE_PROFILE,
            (string) $programme->getPid(),
            false,
            $page,
            $limit
        ));
    }

    /** @param string|null $project unused; see ArticleDbService::setChildrenOn(). */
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
     * The siblings of a profile: the children of its group parents.
     *
     * Only groups are asked about, and a group's own `groupSize` caps how
     * many of its members are listed - which is the editorial decision "this
     * is a group of six" rather than a page size. The HTTP implementation
     * built one URL per group with that limit baked in; here the limits
     * travel as a per-object map so the whole set is still one query.
     *
     * @param Profile[] $profiles
     * @return PromiseInterface
     */
    public function setGroupChildrenOn(array $profiles, int $defaultLimit = 48)
    {
        $groups = [];
        $limits = [];

        foreach ($profiles as $profile) {
            if (!$profile->isGroup()) {
                continue;
            }
            $maxSiblings = $defaultLimit;
            $groupSize = $profile->getGroupSize();
            if (!is_null($groupSize)) {
                $maxSiblings = min($defaultLimit, $groupSize);
            }

            $groups[] = $profile;
            // A group whose size is set to zero still queries for one, which
            // is upstream's behaviour: the page wants to know whether there
            // is anything there at all.
            $limits[$profile->getFileId()] = $maxSiblings > 0 ? $maxSiblings : 1;
        }

        if (!$groups) {
            return new FulfilledPromise([]);
        }

        return new FulfilledPromise(
            $this->documents->setChildrenOn($groups, false, 1, $defaultLimit, $limits)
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
