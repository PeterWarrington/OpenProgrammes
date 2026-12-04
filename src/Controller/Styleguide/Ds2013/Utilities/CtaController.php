<?php
declare(strict_types = 1);

namespace App\Controller\Styleguide\Ds2013\Utilities;

use App\Builders\ClipBuilder;
use App\Builders\CollapsedBroadcastBuilder;
use App\Builders\CollectionBuilder;
use App\Builders\EpisodeBuilder;
use App\Builders\GalleryBuilder;
use App\Builders\MasterBrandBuilder;
use App\Builders\ServiceBuilder;
use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use App\Seed\CatalogueSeeder;
use App\Ds2013\Presenters\Utilities\Cta\LiveCtaPresenter;
use App\DsShared\Helpers\HelperFactory;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class CtaController extends BaseController
{
    use DemoData;

    public function __invoke(
        Request $request,
        CoreEntitiesService $coreEntitiesService,
        HelperFactory $helperFactory,
        UrlGeneratorInterface $router
    ) {
        $this->applyBranding($request, $coreEntitiesService);

        $tvMasterbrand = MasterBrandBuilder::anyTVMasterBrand()->build();
        $radioMasterbrand = MasterBrandBuilder::anyRadioMasterBrand()->build();
        $groups = [];
        $clips = [];
        $clips['Audio'] = ClipBuilder::any()->with(['mediaType' => MediaTypeEnum::AUDIO])->build();
        $clips['Video'] = ClipBuilder::any()->with(['mediaType' => MediaTypeEnum::VIDEO])->build();
        $clips['Unknown (No Network)'] = ClipBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN])->build();
        $clips['Unknown (TV Network)'] = ClipBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN, 'masterBrand' => $tvMasterbrand])->build();
        $clips['Unknown (Radio Network)'] = ClipBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN, 'masterBrand' => $radioMasterbrand])->build();
        $episodes = [];
        $episodes['Audio'] = EpisodeBuilder::any()->with(['mediaType' => MediaTypeEnum::AUDIO])->build();
        $episodes['Video'] = EpisodeBuilder::any()->with(['mediaType' => MediaTypeEnum::VIDEO])->build();
        $episodes['Unknown (No Network)'] = EpisodeBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN])->build();
        $episodes['Unknown (TV Network)'] = EpisodeBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN, 'masterBrand' => $tvMasterbrand])->build();
        $episodes['Unknown (Radio Network)'] = EpisodeBuilder::any()->with(['mediaType' => MediaTypeEnum::UNKNOWN, 'masterBrand' => $radioMasterbrand])->build();
        $groups['Gallery'] = GalleryBuilder::any()->build();
        $groups['Collection'] = CollectionBuilder::any()->build();

        $gallery = $coreEntitiesService->findByPidFull(new Pid('p019kj0y'));
        $collection = $coreEntitiesService->findByPidFull(new Pid('p03f6313'));

        // Sids from the seeded catalogue (src/Seed/CatalogueSeeder.php, which
        // documents this as a contract). Nothing is looked up by them here -
        // they reach App\DsShared\Helpers\LiveBroadcastHelper, which maps a
        // sid to the live-stream destination it can be watched at. This
        // application has no live-stream destination, so the live CTA renders
        // with an empty href, which is what the component does on a real page
        // too.
        $radioServices = [ServiceBuilder::any()->with(['sid' => new Sid(CatalogueSeeder::RADIO_SID)])->build()];
        $tvServices = [ServiceBuilder::any()->with(['sid' => new Sid(CatalogueSeeder::TV_SID)])->build()];
        $radioCollapsedBroadcast = CollapsedBroadcastBuilder::anyLive()->with(['isBlanked' => false, 'services' => $radioServices, 'programmeItem' => $episodes['Audio']])->build();
        $tvCollapsedBroadcast = CollapsedBroadcastBuilder::anyLive()->with(['isBlanked' => false, 'services' => $tvServices, 'programmeItem' => $episodes['Video']])->build();

        $radioCollapsedBroadcastPresenter = new LiveCtaPresenter(
            $radioCollapsedBroadcast,
            null,
            $helperFactory->getPlayTranslationsHelper(),
            $router,
            $helperFactory->getStreamUrlHelper(),
            $helperFactory->getLiveBroadcastHelper(),
            []
        );

        $tvCollapsedBroadcastPresenter = new LiveCtaPresenter(
            $tvCollapsedBroadcast,
            null,
            $helperFactory->getPlayTranslationsHelper(),
            $router,
            $helperFactory->getStreamUrlHelper(),
            $helperFactory->getLiveBroadcastHelper(),
            []
        );

        return $this->renderWithChrome(
            'styleguide/ds2013/Utilities/cta.html.twig',
            [
                'radioCollapsedBroadcastPresenter' => $radioCollapsedBroadcastPresenter,
                'tvCollapsedBroadcastPresenter' => $tvCollapsedBroadcastPresenter,
                'clips' => $clips,
                'episodes' => $episodes,
                'groups' => $groups,
                'gallery' => $gallery,
                'collection' => $collection,
            ]
        );
    }
}
