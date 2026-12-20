<?php
declare(strict_types = 1);

namespace App\Controller\Helpers;

use App\Site\SiteSettings;

use App\Branding\ImageUrlBuilder;
use App\DsShared\Helpers\StreamableHelper;
use BBC\ProgrammesPagesService\Domain\Entity\BroadcastInfoInterface;
use BBC\ProgrammesPagesService\Domain\Entity\Clip;
use BBC\ProgrammesPagesService\Domain\Entity\Contribution;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\Network;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Domain\Entity\Series;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use Cake\Chronos\ChronosInterval;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Schema.org domain language
 * An Episode can belong to a Season and a Series
 * A Season can belong to Series
 * A Series is the top-level item
 */
class SchemaHelper
{
    /** @var UrlGeneratorInterface */
    private $router;

    /** @var StreamableHelper */
    private $streamableHelper;

    /** @var string */
    private $brandName;

    /** @var string */
    private $brandUrl;

    public function __construct(
        UrlGeneratorInterface $router,
        StreamableHelper $streamableHelper,
        string $brandName = '',
        string $brandUrl = '',
        ?SiteSettings $settings = null
    ) {
        $this->router = $router;
        $this->streamableHelper = $streamableHelper;
        // A name and URL set at /admin/site win over the parameters, as they
        // do in the chrome; the strings remain for the unit tests that build
        // this without a container.
        $this->brandName = $settings !== null ? $settings->brandName() : $brandName;
        $this->brandUrl = $settings !== null ? $settings->brandUrl() : $brandUrl;
    }

    public function buildSchemaForActor(Contribution $contribution): array
    {
        return [
            '@type' => 'PerformanceRole',
            'actor' => [
                '@type' => 'Person',
                'name' => $contribution->getContributor()->getName(),
            ],
            'characterName' => $contribution->getCharacterName(),
        ];
    }

    public function getSchemaForSeries(ProgrammeContainer $programme): array
    {
        return [
            '@type' => $programme->isRadio() ? 'RadioSeries' : 'TVSeries',
            'image' => $this->imageUrl($programme->getImage()->getUrl(480)),
            'description' => $programme->getShortSynopsis(),
            'identifier' => $programme->getPid(),
            'name' => $programme->getTitle(),
            'url' => $this->router->generate('find_by_pid', ['pid' => $programme->getPid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    public function prepare($schemaToPrepare, $isArrayOfContexts = false): array
    {
        if ($isArrayOfContexts) {
            $schema = [
                '@context' => 'http://schema.org',
                '@graph' => $schemaToPrepare,
            ];
            return $schema;
        }

        $schemaToPrepare['@context'] = 'http://schema.org';

        return $schemaToPrepare;
    }

    public function getSchemaForEpisode(Episode $episode): array
    {
        return [
            '@type' => $episode->isRadio() ? 'RadioEpisode' : 'TVEpisode',
            'identifier' => $episode->getPid(),
            'episodeNumber' => $episode->getPosition(),
            'description' => $episode->getShortSynopsis(),
            'datePublished' => $episode->getReleaseDate(),
            'image' => $this->imageUrl($episode->getImage()->getUrl(480)),
            'name' => $episode->getTitle(),
            'url' => $this->router->generate('find_by_pid', ['pid' => $episode->getPid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    public function getSchemaForOnDemandEvent(Episode $episode): array
    {
        // Upstream this branched between two externally-hosted on-demand
        // services (one for radio, one for television) and named them
        // literally. This deployment is a single broadcaster with a single
        // on-demand service, so there is one BroadcastService and it is named
        // from configuration.
        $name = $this->brandName;
        $urlBroadcastService = $this->router->generate('home', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $event = [
            '@type' => 'OnDemandEvent',
            'publishedOn' => [
                '@type' => 'BroadcastService',
                'broadcaster' => $this->getSchemaForOrganisation(),
                'name' => $name,
                'url' => $urlBroadcastService,
            ],
            'duration' => (string) new ChronosInterval(null, null, null, null, null, null, $episode->getDuration()),
            'url' => $this->router->generate($this->streamableHelper->getRouteForProgrammeItem($episode), ['pid' => $episode->getPid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];

        if ($episode->getStreamableFrom()) {
            $event['startDate'] = $episode->getStreamableFrom()->format(DATE_ATOM);
        }
        if ($episode->getStreamableUntil()) {
            $event['endDate'] = $episode->getStreamableUntil()->format(DATE_ATOM);
        }

        return $event;
    }

    /**
     * The publishing organisation.
     *
     * Name and URL come from the brand_* parameters - see
     * config/parameters.yaml.dist. The `logo` key the original carried is
     * dropped: it is optional in schema.org and the only honest value would
     * be a fingerprinted asset URL.
     */
    public function getSchemaForOrganisation(): array
    {
        return [
            '@type' => 'Organization',
            'legalName' => $this->brandName,
            'name' => $this->brandName,
            'url' => $this->brandUrl,
        ];
    }

    public function getSchemaForBroadcastEvent(BroadcastInfoInterface $broadcast): array
    {
        return [
            '@type' => 'BroadcastEvent',
            'startDate' => $broadcast->getStartAt()->format(DATE_ATOM),
            'endDate' => $broadcast->getEndAt()->format(DATE_ATOM),
        ];
    }

    /**
     * @param Service|Network $service
     * @return array
     */
    public function getSchemaForService($service): array
    {
        $bbcContext = $this->getSchemaForOrganisation();

        return [
            '@type' => 'BroadcastService',
            'broadcaster' => $bbcContext,
            'name' => $service->getName(),
        ];
    }

    public function getSchemaForSeason(Series $season): array
    {
        return [
            '@type' => $season->isRadio() ? 'RadioSeason' : 'TVSeason',
            'position' => $season->getPosition(),
            'identifier' => $season->getPid(),
            'name' => $season->getTitle(),
            'url' => $this->router->generate('find_by_pid', ['pid' => $season->getPid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    public function buildSchemaForClip(Clip $clip) :array
    {
        $clipSchema = [];
        $clipSchema['@type'] = $clip->isRadio() ? 'RadioClip' : 'TVClip';
        $clipSchema['identifier'] = (string) $clip->getPid();
        $clipSchema['name'] = $clip->getTitle();

        if (!is_null($clip->getReleaseDate())) {
            $clipSchema['datePublished'] = (string) $clip->getReleaseDate();
        }

        $clipSchema['url'] = $this->router->generate('find_by_pid', ['pid' => $clip->getPid()], UrlGeneratorInterface::ABSOLUTE_URL);
        $clipSchema['image'] = $this->imageUrl($clip->getImage()->getUrl(480));
        $clipSchema['description'] = $clip->getShortSynopsis();

        return $clipSchema;
    }

    public function buildSchemaForContributor(Contribution $contribution): array
    {
        $schema = [
            '@type' => 'Role',
            'contributor' => [
                '@type' => 'Person',
                'name' => $contribution->getContributor()->getName(),
            ],
            'roleName' => $contribution->getCreditRole(),
        ];
        if ($contribution->getContributor()->getMusicBrainzId()) {
            $schema['@id'] = $this->router->generate('music_artist', ['mbid' => $contribution->getContributor()->getMusicBrainzId()]);
        }
        return $schema;
    }

    /**
     * Structured data is consumed off-site, so image URLs have to be
     * absolute. Entity::getUrl() builds them against the external image
     * service hardcoded in the pinned programmes-pages-service package, so
     * move them onto this site's own image base first.
     */
    private function imageUrl(string $url): string
    {
        $local = ImageUrlBuilder::localise($url);

        if (strpos($local, '/') !== 0) {
            return $local;
        }

        $context = $this->router->getContext();
        if ($context === null || $context->getHost() === '') {
            // No request context (CLI, or a unit test with a mocked router).
            // A relative URL resolves against the document, which is the
            // right answer when we cannot know the host.
            return $local;
        }
        $host = $context->getHost();

        $port = '';
        if ($context->getScheme() === 'http' && $context->getHttpPort() !== 80) {
            $port = ':' . $context->getHttpPort();
        } elseif ($context->getScheme() === 'https' && $context->getHttpsPort() !== 443) {
            $port = ':' . $context->getHttpsPort();
        }

        return $context->getScheme() . '://' . $host . $port . $local;
    }
}
