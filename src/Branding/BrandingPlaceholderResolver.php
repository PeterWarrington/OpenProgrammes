<?php
declare(strict_types = 1);
namespace App\Branding;

use App\Admin\Editorial\DocumentStore;
use App\Admin\Wysiwyg\EditingContext;
use App\Admin\Wysiwyg\NavConfiguration;
use App\Catalogue\SiteCatalogue;
use App\Translate\TranslateProvider;
use BBC\BrandingClient\Branding;
use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\Programme;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Service\ProgrammesAggregationService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Consider "I'm Sorry I Haven't a Clue" - it is a Radio 4 programme. Radio
 * programmes tend not to have bespoke per-brand theming, instead they inherit
 * their theme from their Service (in this case Radio 4). This however poses
 * a small problem - if we display the Service theme, how shall we show the
 * correct per-programme Title and Navigation?
 *
 * This is solved by the Branding Tool outputting templates that contain
 * placeholder sections such as <!--BRANDING_PLACEHOLDER_TITLE--> and
 * <!--BRANDING_PLACEHOLDER_NAV--> when there is no programme set.
 *
 * This takes a Branding instance that contains those placeholders and a
 * "context" and replaces those placeholders with a title and default
 * navigation, based up the contents of the context.
 */
class BrandingPlaceholderResolver
{
    private const PLACEHOLDER_TITLE = '<!--BRANDING_PLACEHOLDER_TITLE-->';
    private const PLACEHOLDER_NAV = '<!--BRANDING_PLACEHOLDER_NAV-->';

    /** @var UrlGeneratorInterface */
    private $router;

    /** @var TranslateProvider */
    private $translateProvider;

    /** @var ProgrammesService */
    private $programmesService;

    /** @var ProgrammesAggregationService */
    private $aggregationService;

    /** @var DocumentStore */
    private $documents;

    /** @var NavConfiguration */
    private $nav;

    /** @var EditingContext|null */
    private $editing;

    /** @var SiteCatalogue|null */
    private $catalogue;

    public function __construct(
        UrlGeneratorInterface $router,
        TranslateProvider $translateProvider,
        ProgrammesService $programmesService,
        ProgrammesAggregationService $aggregationService,
        DocumentStore $documents,
        NavConfiguration $nav,
        ?EditingContext $editing = null,
        ?SiteCatalogue $catalogue = null
    ) {
        $this->catalogue = $catalogue;
        $this->router = $router;
        $this->translateProvider = $translateProvider;
        $this->programmesService = $programmesService;
        $this->aggregationService = $aggregationService;
        $this->documents = $documents;
        $this->nav = $nav;
        $this->editing = $editing;
    }

    public function resolve(Branding $branding, $context): Branding
    {
        // If the context is not a Programme or Group then don't attempt to resolve
        if (!($context instanceof CoreEntity)) {
            return $branding;
        }

        // Currently placeholders only exist in the bodyFirst section
        return new Branding(
            $branding->getHead(),
            $this->resolvePlaceholders($branding, $context, $branding->getBodyFirst()),
            $branding->getBodyLast(),
            $branding->getColours(),
            $branding->getOptions()
        );
    }

    private function resolvePlaceholders(Branding $branding, $context, string $haystack)
    {
        // Check if the placeholder is present in the haystack, before
        // attempting the replace to avoid doing extra work building the
        // replacement text, if there is nothing to replace.

        // Title
        if (strpos($haystack, self::PLACEHOLDER_TITLE) !== 0) {
            $haystack = str_replace(
                self::PLACEHOLDER_TITLE,
                $this->buildTitle($context),
                $haystack
            );
        }

        // Navigation
        if (strpos($haystack, self::PLACEHOLDER_NAV) !== 0) {
            $haystack = str_replace(
                self::PLACEHOLDER_NAV,
                $this->buildNav($context, $branding),
                $haystack
            );
        }

        return $haystack;
    }

    /**
     * The programme's name in the masthead.
     *
     * On a brand page this is the ONLY place the programme's name is shown at
     * full size - the <h1> in the map is `class="invisible"` - so it is where
     * renaming a programme has to happen for the editing surface to be the
     * page rather than a form next to it.
     *
     * The editing attributes go on the <a> rather than on a <span> inside it,
     * because adding an element would make the editing render structurally
     * different from the published one and the whole arrangement rests on it
     * not being. The browser side suppresses the link's navigation while the
     * name is being edited.
     *
     * The subject is the TLEO's own id, NOT the page's: an episode page's
     * masthead carries the brand's name, and writing the episode's title
     * there would rename the wrong thing.
     */
    private function buildTitle($context): string
    {
        $tleo = $context->getTleo();

        return sprintf(
            '<a href="%s"%s>%s</a>',
            $this->router->generate('find_by_pid', ['pid' => $tleo->getPid()]),
            $this->titleEditingAttributes($tleo),
            $tleo->getTitle()
        );
    }

    private function titleEditingAttributes(CoreEntity $tleo): string
    {
        if ($this->editing === null || !$this->editing->isEditing()) {
            return '';
        }

        return sprintf(
            ' data-edit-subject="programme:%d" data-edit-field="title"'
            . ' data-edit-kind="text" data-edit-label="%s" data-edit-nonav="1"',
            $tleo->getDbId(),
            'Programme name'
        );
    }

    /**
     * The per-programme navigation in the masthead strip.
     *
     * One item per section of the programme that actually has something in it.
     * Availability comes from the denormalised counters on the entity, which
     * is the whole point of them: the chrome renders on every page and must
     * not add queries to do it.
     *
     * Those counters are maintained by whatever writes the content. When all
     * three read zero - which is what unpopulated data looks like, not what an
     * empty programme looks like - we fall back to counting for real. Those
     * counts are cached by the pages service, and the fallback stops costing
     * anything the moment the counters are right.
     *
     * Features (articles) and Profiles are here NOW. They were left out while
     * the only way to ask whether a programme had either was
     * IsiteService::getByProgramme() against an endpoint that no longer
     * exists - one outbound HTTP request per page rendered. Editorial content
     * is in this application's own database since
     * migrations/Version20261109190000, so the question is
     * DocumentStore::publishedCountsForProgramme(): one indexed COUNT over
     * `admin_document` keyed on (parent_pid, state). Deliberately a query and
     * not a stored counter - a counter here would be a twenty-first
     * denormalised column, maintained by a different service than the other
     * twenty, for something that costs nothing to ask.
     */
    private function buildNav($context, Branding $branding): string
    {
        $translate = $this->translateProvider->getTranslate();

        // We've already asserted that $context is a Programme or a Group
        $tleo = $context->getTleo();
        $pid = (string) $tleo->getPid();

        // ---- the automatic strip -------------------------------------
        //
        // Home, then one item per section the programme actually has. The
        // first element of each tuple doubles as the section's KEY - the
        // name the stored configuration refers to it by - which is why the
        // keys are `episodes`, `clips`, `galleries`, `features`, `profiles`
        // and `podcasts` and not route names: a route can be renamed
        // without silently orphaning somebody's navigation.
        $automatic = [[
            'key' => 'home',
            'label' => $translate->translate('home'),
            'url' => $this->router->generate('find_by_pid', ['pid' => $pid]),
            'track' => 'nav_home',
        ]];

        foreach ($this->availableSections($tleo) as $section) {
            [$translationKey, $route, $linkTrack, $pluralisation] = $section;

            $automatic[] = [
                'key' => $translationKey,
                'label' => $translate->translate($translationKey, [], $pluralisation),
                'url' => $this->router->generate($route, ['pid' => $pid]),
                'track' => $linkTrack,
            ];
        }

        // ---- the editorial layer over it -----------------------------
        //
        // App\Admin\Wysiwyg\NavConfiguration can rename an item, hide one,
        // move one and add items of its own. It cannot ADD a built-in
        // section the programme has nothing in, because that link would
        // 404 - availability is a fact about the catalogue, and this is the
        // decision layer over it. With nothing configured the whole of the
        // rest of this method is a no-op, which is the point: a programme
        // that has never been touched gets exactly the strip it got before
        // there was any configuration at all.
        $configured = $this->nav->forProgramme($pid);

        // IS "HOME" OFFERED? A podcast's own page is its downloads list, not
        // a programme page with a map on it, so a podcastable brand drops
        // Home unless a stored row says otherwise. See
        // NavConfiguration::homeIsHiddenByDefault().
        $homeOverride = $configured['sections']['home'] ?? null;
        $showHome = $homeOverride !== null
            ? $homeOverride['visible']
            : !NavConfiguration::homeIsHiddenByDefault($this->isPodcast($tleo));
        $homeLabel = $homeOverride !== null && $homeOverride['label'] !== null
            ? $homeOverride['label']
            : $automatic[0]['label'];
        $automatic[0]['label'] = $homeLabel;

        if (!$configured['sections'] && !$configured['custom']) {
            if (!$showHome) {
                array_shift($automatic);
            }

            return implode('', array_map(
                function (array $item) use ($branding): string {
                    return $branding->buildNavItem($item['label'], $item['url'], $item['track']);
                },
                $automatic
            ));
        }

        // HOME IS ALWAYS FIRST when it is there at all, and its POSITION is
        // never configurable: it is the programme's own page and the root of
        // this strip. It is taken out before the sort and put back at the
        // front, which is what makes the order deterministic and the same on
        // every programme however the rest has been arranged. Only its
        // visibility and its label are read; letting it take part in the sort
        // is what produced "All episodes - Home - Galleries".
        $home = array_shift($automatic);

        $items = [];
        foreach ($automatic as $index => $item) {
            $override = $configured['sections'][$item['key']] ?? null;

            if ($override !== null && !$override['visible']) {
                continue;
            }

            $items[] = [
                'label' => $override !== null && $override['label'] !== null
                    ? $override['label']
                    : $item['label'],
                'url' => $item['url'],
                'track' => $item['track'],
                // An item nobody has moved keeps its place in the automatic
                // order, which is the reading order: episodes, clips,
                // pictures, then the editorial sections, then the podcast.
                'position' => $override !== null ? $override['position'] : 1000 + $index,
                'tiebreak' => $index,
            ];
        }

        foreach ($configured['custom'] as $index => $item) {
            $items[] = [
                'label' => (string) $item['label'],
                'url' => (string) $item['url'],
                'track' => 'nav_custom',
                'position' => (int) $item['position'],
                'tiebreak' => 2000 + $index,
            ];
        }

        usort($items, function (array $a, array $b): int {
            return [$a['position'], $a['tiebreak']] <=> [$b['position'], $b['tiebreak']];
        });

        $navItems = $showHome
            ? [$branding->buildNavItem($home['label'], $home['url'], $home['track'])]
            : [];
        foreach ($items as $item) {
            $navItems[] = $branding->buildNavItem($item['label'], $item['url'], $item['track']);
        }

        return implode('', $navItems);
    }

    /**
     * @return array<array{0: string, 1: string, 2: string, 3: int|null}> [translation key, route, linktrack, pluralisation]
     */
    /**
     * Is this thing a podcast, for the purposes of its navigation?
     *
     * `isPodcastable()` is on ProgrammeContainer and Group, NOT on CoreEntity
     * - an Episode does not have it, and calling it on one is a fatal error
     * on every page about a top-level episode. That is not hypothetical: it
     * is what two tests in BrandingPlaceholderResolverTest caught the first
     * time this question was asked here.
     */
    private function isPodcast(CoreEntity $tleo): bool
    {
        return $tleo instanceof ProgrammeContainer && $tleo->isPodcastable();
    }

    private function availableSections(CoreEntity $tleo): array
    {
        $episodes = $clips = $galleries = 0;

        if ($tleo instanceof ProgrammeContainer) {
            $episodes = $tleo->getAggregatedEpisodesCount();
        }

        if ($tleo instanceof ProgrammeContainer || $tleo instanceof Episode) {
            $clips = $tleo->getAvailableClipsCount();
            $galleries = $tleo->getAggregatedGalleriesCount();
        }

        if ($episodes === 0 && $clips === 0 && $galleries === 0 && $tleo instanceof Programme) {
            [$episodes, $clips, $galleries] = $this->countSections($tleo);
        }

        $sections = [];

        // ONE EPISODE LIST FOR A PODCAST, NOT TWO.
        //
        // A podcastable brand had both "Episodes" (the episode guide) and
        // "Podcast" (the downloads page), which are two views of the same
        // thing: the show's episodes, listed twice. For a podcast the
        // downloads page is the canonical one - it is where the brand page
        // redirects and it is where the feed address is - so it takes the
        // "Episodes" label and the guide is not offered.
        //
        // `/programmes/{pid}/episodes` still redirects to the downloads page
        // (App\Controller\RedirectAndCacheController is not involved; see the
        // route), so an old link still works and there is one URL for "the
        // episodes".
        if ($episodes > 0 && !$this->isPodcast($tleo)) {
            $sections[] = ['episodes', 'programme_episodes', 'nav_episodes', null];
        }

        if ($clips > 0) {
            $sections[] = ['clips', 'programme_clips', 'nav_clips', null];
        }

        if ($galleries > 0) {
            $sections[] = ['galleries', 'programme_galleries', 'nav_galleries', null];
        }

        // Collections an editor made inside the programme (a brand's "the
        // scenes" set, say). Only when there is one: a nav item for an empty
        // list is a link to nothing.
        if ($this->catalogue !== null && $this->catalogue->collectionPidsWithin($tleo->getDbId()) !== []) {
            $sections[] = ['collections', 'programme_collections', 'nav_collections', null];
        }

        // Editorial pages. "Features" rather than "Articles" because that is
        // what templates/articles/index.html.twig calls them on the page the
        // link goes to, and a nav item that renames its own destination is a
        // small lie.
        $documents = $this->documents->publishedCountsForProgramme((string) $tleo->getPid());

        if ($documents['article'] > 0) {
            $sections[] = ['features', 'programme_article_listings', 'nav_features', null];
        }

        if ($documents['profile'] > 0) {
            $sections[] = ['profiles', 'programme_profile_listings', 'nav_profiles', null];
        }

        // The downloads section. Labelled "Podcast", singular - the section is
        // one feed to subscribe to, and the per-episode downloads live inside
        // it. The pluralisation argument is what picks the singular form out
        // of the `podcasts` message; the route and the linktrack keep their
        // `downloads` names, which are the URL and an analytics label rather
        // than anything a reader sees.
        //
        // `isPodcastable` is the editorial flag the podcast page and its RSS
        // feed are gated on too, so the three agree about which programmes
        // have the section at all.
        if ($this->isPodcast($tleo)) {
            // ONE ENTRY, LABELLED "EPISODES", pointing at the downloads page.
            //
            // It used to say "Podcast" and sit next to an "Episodes" entry
            // pointing at the episode guide - two nav items for two views of
            // the same list. "Episodes" is the honest word for what the page
            // holds; the FEED, which is the thing a podcaster hands to Apple
            // Podcasts, is offered prominently on the page itself rather than
            // as a nav item, because it is not a page to read.
            //
            // The first element is the SECTION KEY the stored navigation
            // refers to, so "rename Episodes" and "hide Episodes" mean the
            // same thing whether or not the programme is a podcast.
            $sections[] = ['episodes', 'programme_podcast_episodes_download', 'nav_downloads', null];
        }

        return $sections;
    }

    /**
     * The fallback described on buildNav(). Every call here is cached by the
     * pages service.
     *
     * @return int[] [episodes, clips, galleries]
     */
    private function countSections(Programme $tleo): array
    {
        $episodes = $tleo instanceof ProgrammeContainer
            ? $this->programmesService->countEpisodeGuideChildren($tleo)
            : 0;

        $clips = $this->aggregationService->countStreamableDescendantClips($tleo);

        // No count method for galleries; asking for one is the cheapest
        // "are there any".
        $galleries = count($this->aggregationService->findDescendantGalleries($tleo, 1, 1));

        return [$episodes, $clips, $galleries];
    }
}
