<?php
declare(strict_types = 1);
namespace Tests\App\Branding;

use App\Admin\Editorial\DocumentStore;
use App\Admin\Wysiwyg\NavConfiguration;
use App\Branding\BrandingPlaceholderResolver;
use App\Catalogue\SiteCatalogue;
use App\Translate\TranslateProvider;
use BBC\BrandingClient\Branding;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\ProgrammesAggregationService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use PHPUnit\Framework\TestCase;
use PHPUnit_Framework_MockObject_MockObject;
use RMP\Translate\Translate;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollectionBuilder;

class BrandingPlaceholderResolverTest extends TestCase
{
    private $resolver;

    /** @var ProgrammesService|PHPUnit_Framework_MockObject_MockObject */
    private $programmesService;

    /** @var ProgrammesAggregationService|PHPUnit_Framework_MockObject_MockObject */
    private $aggregationService;

    /** @var DocumentStore|PHPUnit_Framework_MockObject_MockObject */
    private $documents;

    /** @var NavConfiguration|PHPUnit_Framework_MockObject_MockObject */
    private $nav;

    public function setUp()
    {
        $routeCollectionBuilder = new RouteCollectionBuilder();
        $routeCollectionBuilder->add('/programmes/{pid}', '', 'find_by_pid');
        $routeCollectionBuilder->add('/programmes/{pid}/episodes', '', 'programme_episodes');
        $routeCollectionBuilder->add('/programmes/{pid}/clips', '', 'programme_clips');
        $routeCollectionBuilder->add('/programmes/{pid}/galleries', '', 'programme_galleries');
        $routeCollectionBuilder->add('/programmes/{pid}/collections', '', 'programme_collections');
        $routeCollectionBuilder->add('/programmes/{pid}/episodes/downloads', '', 'programme_podcast_episodes_download');
        $routeCollectionBuilder->add('/programmes/{pid}/articles', '', 'programme_article_listings');
        $routeCollectionBuilder->add('/programmes/{pid}/profiles', '', 'programme_profile_listings');

        $router = new UrlGenerator(
            $routeCollectionBuilder->build(),
            new RequestContext()
        );

        $translate = $this->createMock(Translate::class);

        $translate->method('translate')
            ->will($this->returnArgument(0));

        /** @var TranslateProvider|PHPUnit_Framework_MockObject_MockObject $translateProvider */
        $translateProvider = $this->createMock(TranslateProvider::class);
        $translateProvider->method('getTranslate')->willReturn($translate);

        // The counter fallback in the resolver only runs when every
        // denormalised count on the entity reads zero; these mocks return 0
        // and [] by default, so it finds nothing.
        $this->programmesService = $this->createMock(ProgrammesService::class);
        $this->aggregationService = $this->createMock(ProgrammesAggregationService::class);

        // Editorial pages: the resolver asks how many PUBLISHED articles and
        // profiles a programme has, which is one indexed COUNT. No pages by
        // default, so the nav is unchanged unless a test says otherwise.
        $this->documents = $this->createMock(DocumentStore::class);
        $this->documents->method('publishedCountsForProgramme')
            ->willReturn(['article' => 0, 'profile' => 0]);

        // The stored navigation layer. Nothing configured by default, which
        // is the case that has to leave the automatic strip alone - every
        // assertion in this class is about the automatic strip, so if the
        // configuration layer were not a no-op when empty, they would all
        // move.
        $this->nav = $this->createMock(NavConfiguration::class);
        $this->nav->method('forProgramme')->willReturn(['sections' => [], 'custom' => []]);

        $this->router = $router;
        $this->translateProvider = $translateProvider;
        $this->resolver = new BrandingPlaceholderResolver(
            $router,
            $translateProvider,
            $this->programmesService,
            $this->aggregationService,
            $this->documents,
            $this->nav
        );
    }

    /** @var UrlGenerator */
    private $router;

    /** @var TranslateProvider */
    private $translateProvider;

    private function resolverWithCollections(array $collectionPids): BrandingPlaceholderResolver
    {
        $catalogue = $this->createMock(SiteCatalogue::class);
        $catalogue->method('collectionPidsWithin')->willReturn($collectionPids);

        return new BrandingPlaceholderResolver(
            $this->router,
            $this->translateProvider,
            $this->programmesService,
            $this->aggregationService,
            $this->documents,
            $this->nav,
            null,
            $catalogue
        );
    }

    public function testAProgrammeWithACollectionLinksToItsCollections()
    {
        $resolvedBranding = $this->resolverWithCollections(['p0000001'])->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 0, 1, 0)
        );

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/clips" data-linktrack="nav_clips">clips</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/collections" data-linktrack="nav_collections">collections</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    public function testAProgrammeWithNoCollectionHasNoCollectionsLink()
    {
        $resolvedBranding = $this->resolverWithCollections([])->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 0, 1, 0)
        );

        $this->assertNotContains('nav_collections', $resolvedBranding->getBodyFirst());
    }

    public function testContextIsNull()
    {
        $branding = $this->branding();
        $context = null;
        $this->assertSame($branding, $this->resolver->resolve($branding, $context));
    }

    public function testContextIsUnknownClass()
    {
        $branding = $this->branding();
        $context = $this->createMock(Service::class);
        $this->assertSame($branding, $this->resolver->resolve($branding, $context));
    }

    public function testContextTleoIsProgrammeContainerWithoutEpisodesClipsAndGalleries()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 0, 0, 0)
        );

        $this->assertContains('<a href="/programmes/b0000001">MyTitle</a>', $resolvedBranding->getBodyFirst());

        // Only has a Home link
        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001" data-linktrack="nav_home">home</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    public function testContextTleoIsProgrammeContainerWithEpisodesClipsAndGalleries()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 1, 1, 1)
        );

        $this->assertContains('<a href="/programmes/b0000001">MyTitle</a>', $resolvedBranding->getBodyFirst());

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001" data-linktrack="nav_home">home</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/episodes" data-linktrack="nav_episodes">episodes</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/clips" data-linktrack="nav_clips">clips</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/galleries" data-linktrack="nav_galleries">galleries</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }


    public function testContextTleoIsEpisodeWithOnlyClips()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(Episode::class, 0, 1, 0)
        );

        $this->assertContains('<a href="/programmes/b0000001">MyTitle</a>', $resolvedBranding->getBodyFirst());

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001" data-linktrack="nav_home">home</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/clips" data-linktrack="nav_clips">clips</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    public function testContextTleoIsEpisodeWithOnlyGalleries()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(Episode::class, 0, 0, 1)
        );

        $this->assertContains('<a href="/programmes/b0000001">MyTitle</a>', $resolvedBranding->getBodyFirst());

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001" data-linktrack="nav_home">home</a></li>' .
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/galleries" data-linktrack="nav_galleries">galleries</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    /**
     * The section is labelled "Podcast" - singular, because it is one feed -
     * while the URL and the linktrack keep their `downloads` names.
     */
    public function testPodcastableProgrammeContainerGetsAPodcastLink()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 1, 0, 0, true)
        );

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/episodes/downloads"'
            . ' data-linktrack="nav_downloads">episodes</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    /**
     * `isPodcastable` is the one signal, and it is the same one the podcast
     * page and the RSS feed are gated on.
     */
    public function testAProgrammeThatIsNotPodcastableGetsNoDownloadsLink()
    {
        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 1, 0, 0, false)
        );

        $this->assertNotContains('nav_downloads', $resolvedBranding->getBodyFirst());
    }

    public function testSectionsAreCountedForRealWhenEveryCounterReadsZero()
    {
        // Unpopulated counters look exactly like an empty programme, so the
        // resolver asks the pages service rather than trusting the zeroes.
        $this->programmesService->method('countEpisodeGuideChildren')->willReturn(4);
        $this->aggregationService->method('countStreamableDescendantClips')->willReturn(2);

        $resolvedBranding = $this->resolver->resolve(
            $this->branding(),
            $this->buildContext(ProgrammeContainer::class, 0, 0, 0)
        );

        $this->assertContains(
            '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/episodes" data-linktrack="nav_episodes">episodes</a></li>'
            . '<li class="br-nav__item"><a class="br-nav__link" href="/programmes/b0000001/clips" data-linktrack="nav_clips">clips</a></li>',
            $resolvedBranding->getBodyFirst()
        );
    }

    private function branding()
    {
        return new Branding(
            '<branding-head/>',
            '<branding-bodyfirst><!--BRANDING_PLACEHOLDER_TITLE-->||<!--BRANDING_PLACEHOLDER_NAV--></branding-bodyfirst>',
            '<branding-bodylast/>',
            ['body' => ['bg' => '#eeeeee']],
            []
        );
    }

    private function buildContext(
        string $tleoClassName,
        int $episodesCount = 0,
        int $clipsCount = 0,
        int $galleriesCount = 0,
        bool $isPodcastable = false
    ) {
        $tleo = $this->createMock($tleoClassName);
        $tleo->method('getTitle')->willReturn('MyTitle');
        $tleo->method('getPid')->willReturn(new Pid('b0000001'));

        if (method_exists($tleo, 'getAggregatedEpisodesCount')) {
            $tleo->method('getAggregatedEpisodesCount')->willReturn($episodesCount);
        }

        if (method_exists($tleo, 'getAvailableClipsCount')) {
            $tleo->method('getAvailableClipsCount')->willReturn($clipsCount);
        }

        if (method_exists($tleo, 'getAggregatedGalleriesCount')) {
            $tleo->method('getAggregatedGalleriesCount')->willReturn($galleriesCount);
        }

        if (method_exists($tleo, 'isPodcastable')) {
            $tleo->method('isPodcastable')->willReturn($isPodcastable);
        }

        $context = $this->createMock(Episode::class);
        $context->method('getTleo')->willReturn($tleo);

        return $context;
    }
}
