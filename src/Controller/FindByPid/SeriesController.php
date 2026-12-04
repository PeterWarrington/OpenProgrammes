<?php
declare(strict_types = 1);
namespace App\Controller\FindByPid;

use App\Controller\BaseController;
use App\Controller\Helpers\StructuredDataHelper;
use App\Controller\Traits\IndexerTrait;
use App\Ds2013\Presenters\Utilities\Paginator\PaginatorPresenter;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Domain\Entity\Series;
use BBC\ProgrammesPagesService\Service\CollapsedBroadcastsService;
use BBC\ProgrammesPagesService\Service\ProgrammesAggregationService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use BBC\ProgrammesPagesService\Service\PromotionsService;

/**
 * A SERIES' own page.
 *
 * ===================== WHY THIS EXISTS AT ALL =============================
 *
 * It renders `find_by_pid/example_entity.html.twig` upstream - the
 * placeholder whose own comment says "I am a placeholder so we can show
 * something for find by pid pages that we have not yet started working on",
 * and whose heading is literally "It Lives!". That is upstream dead code this
 * fork inherited, and it was USER-VISIBLE: clicking a series in an episode
 * guide, in a breadcrumb or in the catalogue tree landed on it. A series is a
 * normal thing to click to.
 *
 * ===================== WHY NOT TlecController =============================
 *
 * A top-level series already gets the brand page: `FindByPidRouterSubscriber`
 * sends any ProgrammeContainer with no parent to TlecController, and only a
 * container WITH a parent arrives here. So this page's job is the one the
 * brand page cannot do - "this is series 2 of Bramble Hill, here are its five
 * episodes, here is where it sits" - and reusing the brand page would mean
 * the DsAmen map, fifteen injected services and five external APIs
 * (recommendations, related topics, the favourites button, the live promo,
 * adverts) for a page whose content is a list of its own children.
 *
 * It is therefore built out of the Ds2013 pieces the episode page, the clip
 * page, the gallery page and the episode guide are built out of, and the
 * episode list is the SAME `episodeGuideList` presenter the episode guide
 * uses, with the same pagination and the same upcoming-broadcast badges.
 * There is no second renderer for an episode row.
 *
 * ===================== AND WHY IT IS AN EDITING SURFACE ===================
 *
 * `find_by_pid` is already in App\Admin\Wysiwyg\SurfaceRegistry, so
 * /admin/edit/programmes/<a series pid> was already being rendered - at the
 * placeholder, which had nothing marked up on it. The template marks the
 * title, the synopsis, the featured items and the episode list, which makes
 * in-context episode creation reachable from the series itself rather than
 * only from its episode guide. Everything the editing surface adds is
 * injected client-side, so the served markup is byte-identical to the
 * published page - which `local/bin/wysiwyg-structural-identity.sh` checks.
 */
class SeriesController extends BaseController
{
    use IndexerTrait;

    /** The episode guide's own page size, because this is the same list. */
    private const LIMIT = 30;

    public function __invoke(
        ProgrammeContainer $programme,
        ProgrammesService $programmesService,
        ProgrammesAggregationService $aggregationService,
        CollapsedBroadcastsService $collapsedBroadcastsService,
        PromotionsService $promotionsService,
        StructuredDataHelper $structuredDataHelper
    ) {
        $this->setIstatsProgsPageType('programmes_series');
        $this->setContextAndPreloadBranding($programme);
        $this->setInternationalStatusAndTimezoneFromContext($programme);

        $page = $this->getPage();

        $children = $programmesService->findEpisodeGuideChildren($programme, self::LIMIT, $page);

        // Page one always answers 200 even for a series with nothing in it,
        // so that a search engine does not drop a programme that is between
        // commissions - the same rule as the episode guide, for the same
        // reason. An out-of-bounds page is a 404.
        if (!$children && $page !== 1) {
            throw $this->createNotFoundException('Page does not exist');
        }

        $paginator = null;
        if ($children) {
            $total = $programmesService->countEpisodeGuideChildren($programme);
            if ($total > self::LIMIT) {
                $paginator = new PaginatorPresenter($page, self::LIMIT, $total);
            }
        }

        $upcomingBroadcasts = [];
        if ($programme->getFirstBroadcastDate() !== null) {
            $upcomingBroadcasts = $this->getUpcomingBroadcastsIndexedByProgrammePid(
                $programme,
                $collapsedBroadcastsService
            );
        }

        // Each of these is behind its denormalised count, which is what
        // App\Admin\Denormalisation\Denormaliser maintains: a series with no
        // clips costs no query to find that out.
        $clips = [];
        if ($programme->getAvailableClipsCount() > 0) {
            $clips = $aggregationService->findStreamableDescendantClips($programme, 4);
        }

        $galleries = [];
        if ($programme->getAggregatedGalleriesCount() > 0) {
            $galleries = $aggregationService->findDescendantGalleries($programme, 4);
        }

        // A series' own featured items, PLUS anything its brand cascades down
        // to it: `findActivePromotionsByContext()` resolves the ancestry. The
        // domain `Promotion` exposes neither its context nor its cascade
        // flag, so the page cannot tell the two apart - exactly as the brand
        // and episode pages cannot - and the editing surface is what says so:
        // a card whose pid is not among the ones the catalogue API reports for
        // THIS programme cannot be opened, and the surface says whose it is
        // instead of opening an empty panel.
        $promotions = $promotionsService->findActivePromotionsByContext($programme);

        $this->overridenDescription = $programme->getShortSynopsis();

        return $this->renderWithChrome('find_by_pid/series.html.twig', [
            'programme' => $programme,
            'children' => $children,
            'paginatorPresenter' => $paginator,
            'upcomingBroadcasts' => $upcomingBroadcasts,
            'clips' => $clips,
            'galleries' => $galleries,
            'promotions' => $promotions,
            'schema' => $this->getSchema($structuredDataHelper, $programme, $children, $upcomingBroadcasts),
        ]);
    }

    /**
     * @param (Episode|Series)[] $children
     * @param array $upcomingBroadcasts
     */
    private function getSchema(
        StructuredDataHelper $structuredDataHelper,
        ProgrammeContainer $programme,
        array $children,
        array $upcomingBroadcasts
    ): array {
        $schemaContext = $structuredDataHelper->getSchemaForProgrammeContainer($programme);

        $ancestry = array_slice($programme->getAncestry(), 1);
        if ($ancestry) {
            $tleo = array_pop($ancestry);
            foreach ($ancestry as $ancestor) {
                $schemaContext['partOfSeason'] = $structuredDataHelper
                    ->getSchemaForProgrammeContainer($ancestor);
            }
            $schemaContext['partOfSeries'] = $structuredDataHelper
                ->getSchemaForProgrammeContainer($tleo);
        }

        foreach ($children as $child) {
            if ($child instanceof Series) {
                $schemaContext['containsSeason'][] = $structuredDataHelper
                    ->getSchemaForProgrammeContainer($child);
            } elseif ($child instanceof Episode) {
                $episodeSchema = $structuredDataHelper->getSchemaForEpisode($child, false);
                $publication = null;
                if (isset($upcomingBroadcasts[(string) $child->getPid()])) {
                    $publication = $structuredDataHelper->getSchemaForCollapsedBroadcast(
                        $upcomingBroadcasts[(string) $child->getPid()]
                    );
                }
                if ($publication !== null) {
                    $episodeSchema['publication'] = $publication;
                }
                $schemaContext['episode'][] = $episodeSchema;
            }
        }

        return $structuredDataHelper->prepare($schemaContext);
    }
}
