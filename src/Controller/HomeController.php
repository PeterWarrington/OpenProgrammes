<?php
declare(strict_types = 1);
namespace App\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Editorial\DocumentReader;
use App\Admin\Editorial\DocumentStore;
use App\Catalogue\ServiceProgrammes;
use App\Catalogue\SiteCatalogue;
use App\Site\SiteSettings;
use BBC\ProgrammesCachingLibrary\CacheInterface;
use BBC\ProgrammesPagesService\Domain\Entity\Programme;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\ResultSetMapping;
use InvalidArgumentException;

/**
 * THE FRONT OF THE SITE, organised around CONTENT and editorial COLLECTIONS.
 *
 * In order, each section left out entirely when it has nothing in it:
 *
 *   1. FEATURED - the newest published article, as one large card.
 *   2. LATEST CLIPS - the newest streamable clips, as the ordinary clip
 *      cards, with a link to every clip (/programmes/clips).
 *   3. SHELVES - one row per top-level COLLECTION, in the admin's order,
 *      showing its member programmes in the Members panel's order. This is
 *      how an editor arranges the front page: make a collection called
 *      "Drama", add programmes to it.
 *   4. MORE PROGRAMMES - top-level brands on NO shelf, most recently active
 *      first, so nothing is reachable only through the A-Z; with a link to
 *      the A-Z.
 *   5. LATEST FEATURES - the articles after the featured one, with a link to
 *      every feature (/programmes/articles).
 *   6. BROWSE BY CHANNEL - one line of links.
 *
 * ===================== WHY NOT GENRES, AND WHY NOT CHANNELS ===============
 *
 * The obvious ways to organise a programmes site are by genre and by
 * channel, and neither works here. There ARE no genres: the category table
 * is empty and there is no admin for it. And this page used to be big
 * master-brand cards - "TV", "Radio", "Podcasts" - which says how a programme
 * reaches people rather than what it is, and on an installation that only
 * publishes a podcast is one card leading to one A-Z. COLLECTIONS are
 * already editorial groupings an editor controls from the admin, so they
 * become the page's structure, and the channels are DEMOTED to a compact
 * list at the bottom: still there for the reader who thinks in channels, no
 * longer the first thing anybody sees.
 *
 * ===================== WHERE A CHANNEL LINK GOES ==========================
 *
 * A master brand has no page of its own, so its link goes to its CHANNEL:
 * the SCHEDULE of its network's default service when anything has ever been
 * broadcast on it, otherwise that channel's A-Z (App\Controller\AtozController)
 * - a schedule with nothing on it is an empty grid, which is every channel on
 * a new installation and a podcast channel for ever. Whether a service has a
 * schedule is decided in ONE place, ServiceProgrammes::hasSchedule(), which
 * the schedule page also consults. A master brand with nowhere to go is
 * plain text rather than a dead link.
 *
 * `master_brand.position IS NULL` means "not listed"; see
 * CatalogueQueries::homepageMasterBrands(). The two empty-state sentences
 * ("nothing is set up" and "everything is hidden") are kept, under the
 * channel heading where they belong.
 *
 * The queries are App\Catalogue\SiteCatalogue's, cached on the pool admin
 * writes clear.
 */
class HomeController extends BaseController
{
    private const LATEST_CLIPS = 8;
    private const PER_SHELF = 8;
    private const MORE_PROGRAMMES = 12;
    /** The featured one plus the "Latest features" row. */
    private const ARTICLES = 7;

    public function __invoke(
        EntityManagerInterface $em,
        CacheInterface $cache,
        CatalogueQueries $catalogue,
        ServiceProgrammes $serviceProgrammes,
        SiteCatalogue $site,
        ProgrammesService $programmesService,
        DocumentReader $documents,
        SiteSettings $settings,
        CoreEntitiesService $entities
    ) {
        $this->setIstatsProgsPageType('home_index');

        $articles = $documents->latestPublished(DocumentStore::TYPE_ARTICLE, 1, self::ARTICLES)->getDomainModels();
        [$featured, $latestFeatures] = $this->featured($settings, $documents, $entities, $articles);

        // Chosen in the admin (/admin/homepage), or every top-level collection.
        $shelfSetting = $settings->homepageShelves();
        $chosenShelves = $shelfSetting['mode'] === SiteSettings::MODE_CHOSEN ? $shelfSetting['pids'] : null;
        // Hidden sections are not queried. Hidden shelves count as none, so
        // "Programmes" then lists every programme rather than leaving out the
        // ones on shelves nobody can see; hidden programmes give the first
        // shelf the A-Z link the programmes list would have carried.
        $sections = $settings->homepageSections();
        $shows = array_flip($sections);
        if (!isset($shows['shelves'])) {
            $chosenShelves = [];
        }
        $shelves = $chosenShelves === [] ? [] : $site->shelves(self::PER_SHELF, $chosenShelves);

        return $this->renderWithChrome('home/show.html.twig', [
            // CAST, and not incidentally: `getSingleScalarResult()` on a
            // COUNT returns a STRING, and the template pluralises on this
            // value - `tr('programmes', count)` takes the plural branch only
            // for an int, and passes a string through as substitutions, which
            // is a type error out of the vendor translator and a 500 on the
            // front page.
            'programme_count' => (int) $this->countProgrammesAndGroups($em, $cache),
            'banner' => $settings->homepageBanner(),
            'sections' => $sections,
            'featured' => $featured,
            'latest_features' => isset($shows['features']) ? $latestFeatures : [],
            'latest_clips' => isset($shows['clips']) ? $this->latestClips($site, $programmesService) : [],
            'shelves' => $shelves,
            'more_programmes' => isset($shows['programmes'])
                ? $site->unshelvedProgrammes(self::MORE_PROGRAMMES, $chosenShelves)
                : [],
            'master_brands' => isset($shows['channels'])
                ? $this->withLinks($catalogue->homepageMasterBrands(), $serviceProgrammes)
                : [],
            'master_brands_total' => isset($shows['channels']) ? $catalogue->masterBrandCount() : 0,
        ]);
    }

    /**
     * The featured item and the "Latest features" row.
     *
     * Chosen at /admin/homepage (App\Site\SiteSettings::homepageFeatured()):
     * NOTHING (the default - every article is in "Latest features"), the
     * NEWEST article, ONE article, a PROGRAMME, or any ADDRESS. Whatever it
     * is arrives at the template in one shape. Something chosen that has
     * since gone - an unpublished article, a deleted programme - is nothing,
     * never a broken slot.
     *
     * @param mixed[] $articles newest first
     * @return array{0: ?array, 1: mixed[]}
     */
    private function featured(
        SiteSettings $settings,
        DocumentReader $documents,
        CoreEntitiesService $entities,
        array $articles
    ): array {
        $setting = $settings->homepageFeatured();
        $rest = array_slice($articles, 0, self::ARTICLES - 1);

        switch ($setting['mode']) {
            case SiteSettings::MODE_AUTOMATIC:
                return isset($articles[0])
                    ? [$this->articleCard($articles[0]), array_slice($articles, 1)]
                    : [null, []];

            case SiteSettings::MODE_CHOSEN:
                $chosen = $documents->publishedSummary(DocumentStore::TYPE_ARTICLE, (string) $setting['content_id']);
                if ($chosen === null) {
                    return [null, $rest];
                }
                $others = array_values(array_filter($articles, function ($article) use ($chosen): bool {
                    return $article->getKey() !== $chosen->getKey();
                }));

                return [$this->articleCard($chosen), array_slice($others, 0, self::ARTICLES - 1)];

            case SiteSettings::MODE_PROGRAMME:
                try {
                    $entity = $entities->findByPidFull(new Pid((string) $setting['pid']));
                } catch (InvalidArgumentException $e) {
                    $entity = null;
                }
                if ($entity === null) {
                    return [null, $rest];
                }

                return [[
                    'title' => $entity->getTitle(),
                    'href' => $this->generateUrl('find_by_pid', ['pid' => (string) $entity->getPid()]),
                    // The image helper takes a picture's PID; an article's
                    // getImage() already is one, a programme's is an object.
                    'image' => $entity->getImage() ? (string) $entity->getImage()->getPid() : null,
                    'synopsis' => $entity->getShortSynopsis(),
                ], $rest];

            case SiteSettings::MODE_URL:
                return [[
                    'title' => $setting['title'],
                    'href' => $setting['url'],
                    'image' => $setting['image_pid'],
                    'synopsis' => $setting['synopsis'],
                ], $rest];

            default:
                return [null, $rest];
        }
    }

    /** @param mixed $article a document summary model */
    private function articleCard($article): array
    {
        return [
            'title' => $article->getTitle(),
            'href' => $this->generateUrl('programme_article', ['key' => $article->getKey(), 'slug' => $article->getSlug()]),
            'image' => $article->getImage(),
            'synopsis' => $article->getShortSynopsis(),
        ];
    }

    /**
     * The newest clips as domain objects, for the shared clip-card partial.
     *
     * @return Programme[]
     */
    private function latestClips(SiteCatalogue $site, ProgrammesService $programmesService): array
    {
        $pids = [];
        foreach ($site->latestClipPids(self::LATEST_CLIPS) as $pid) {
            try {
                $pids[] = new Pid($pid);
            } catch (InvalidArgumentException $e) {
                // Not renderable; see Clips\IndexController.
            }
        }

        return $pids ? array_values($programmesService->findByPids($pids, 'Clip')) : [];
    }

    /**
     * Work out where each channel's entry goes, and what it says underneath.
     *
     * `detail` is a TRANSLATION KEY rather than a translated string: the
     * controller has no business choosing the reader's language, and the
     * template already has `tr()`.
     *
     * In the controller rather than in the template because the decision
     * involves a query (has anything ever been broadcast on this service) and
     * a template that queries is a template nobody can read.
     *
     * @param array[] $rows
     * @return array[]
     */
    private function withLinks(array $rows, ServiceProgrammes $serviceProgrammes): array
    {
        foreach ($rows as $index => $row) {
            $servicePid = $row['service_pid'] ?? null;
            if ($servicePid === null) {
                $rows[$index]['href'] = '';
                $rows[$index]['detail'] = '';
                continue;
            }

            if ($serviceProgrammes->hasSchedule((int) $row['service_id'])) {
                $rows[$index]['href'] = $this->generateUrl('schedules_by_day', ['pid' => $servicePid]);
                $rows[$index]['detail'] = 'schedules';
            } else {
                $rows[$index]['href'] = $this->generateUrl('service_atoz', ['pid' => $servicePid]);
                $rows[$index]['detail'] = 'programmes';
            }
        }

        return $rows;
    }

    private function countProgrammesAndGroups(
        EntityManagerInterface $em,
        CacheInterface $cache
    ) {
        $ttl = CacheInterface::NORMAL;
        $key = $cache->keyHelper(__CLASS__, __FUNCTION__, $ttl);

        // This is very naughty, as all Programmes query logic should be in
        // programmes-pages-service. But we'll make an exception here as it
        // really is a one-off.
        // Use a native query here because providing an accurate value by
        // excluding embargoed items takes too long, and it's not worth adding
        // an index to the table for this one query.
        return $cache->getOrSet($key, $ttl, function () use ($em) {
            $qText = "SELECT COUNT(*) as cnt FROM core_entity c";

            $rms = new ResultSetMapping();
            $rms->addScalarResult('cnt', 'cnt');

            return $em->createNativeQuery($qText, $rms)->getSingleScalarResult();
        });
    }
}
