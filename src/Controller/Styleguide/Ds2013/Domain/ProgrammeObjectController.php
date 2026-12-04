<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Domain;

use App\Builders\BrandBuilder;
use App\Builders\EpisodeBuilder;
use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ProgrammesAggregationService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Cake\Chronos\Date;
use Symfony\Component\HttpFoundation\Request;

class ProgrammeObjectController extends BaseController
{
    use DemoData;

    /**
     * The demo catalogue. See src/Seed/CatalogueSeeder.php.
     *
     * Every example on this page is built from one of these four, which is
     * why the page needs real rows: a programme card's play button, its
     * availability wording and its branding all come from the catalogue, and
     * a hand-made stub would show what the stub says rather than what the
     * application does.
     */
    private const TV_PROGRAMME = 'b006q2x0';
    private const TV_CLIP = 'p0170bpd';
    private const RADIO_PROGRAMME = 'b006qpgr';
    private const RADIO_CLIP = 'p017w3h4';

    public function __invoke(
        ProgrammesService $programmesService,
        CoreEntitiesService $coreEntitiesService,
        ProgrammesAggregationService $programmeAggregationService,
        ServicesService $servicesService,
        Request $request
    ) {

        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        $programme = $programmesService->findByPidFull(new Pid(self::TV_PROGRAMME));
        $radioProgramme = $programmesService->findByPidFull(new Pid(self::RADIO_PROGRAMME));
        $videoClip = $programmesService->findByPidFull(new Pid(self::TV_CLIP));
        $radioClip = $programmesService->findByPidFull(new Pid(self::RADIO_CLIP));

        // AVAILABLE episodes, not just episodes. Every card on this page
        // shows a play button, and `streamable` means "there is a file" -
        // which is App\Media\MediaUploader's business, so an episode with no
        // media attached is honestly unavailable and cannot carry one.
        $episodes = $programme === null
            ? []
            : $programmeAggregationService->findStreamableOnDemandEpisodes($programme, 1);
        $radioEpisodes = $radioProgramme === null
            ? []
            : $programmeAggregationService->findStreamableOnDemandEpisodes($radioProgramme, 1);

        if (!$episodes || !$radioEpisodes || $videoClip === null || $radioClip === null) {
            return $this->renderWithoutDemoData(
                'Programme objects',
                'a television programme and a radio programme, each with an available episode '
                . 'and a clip'
            );
        }

        $episode = $episodes[0];
        $radioEpisode = $radioEpisodes[0];
        $masterBrand = $episode->getMasterBrand();
        $title = $episode->getTitle();
        $synopses = $episode->getSynopses();
        $image = $episode->getImage();
        $tvService = $masterBrand->getName();

        $radioMasterBrand = $radioEpisode->getMasterBrand();
        $radioService = $radioMasterBrand->getName();
        $radioTitle = $radioEpisode->getTitle();
        $radioSynopses = $radioEpisode->getSynopses();
        $radioImage = $radioEpisode->getImage();

        $moreThanOneYear = Date::create()->addYear(1);
        $moreThanTwoYears = Date::create()->addYear(10);


        return $this->renderWithChrome('styleguide/ds2013/domain/programme_object.html.twig', [

            'episode' => $episode,
            'episodeAvailableLong' => $this->getProgramme($moreThanOneYear, $programme, $title, $synopses, $image, $masterBrand),
            'episodeAvailableIndefinitely' => $this->getProgramme($moreThanTwoYears, $programme, $title, $synopses, $image, $masterBrand),
            'episodeWithNoImage' => $this->getProgramme($moreThanTwoYears, $programme, $title, $synopses, $image, $masterBrand, true, 'audio_video', false),
            'unavailableEpisodeWithNoImage' => $this->getProgramme(null, $programme, $title, $synopses, $image, $masterBrand, false, 'audio_video', false),
            'radioEpisode' => $this->getProgramme($moreThanOneYear, $radioProgramme, $radioTitle, $radioSynopses, $radioImage, $radioMasterBrand, true, 'audio'),
            'radioEpisodeAvailablityLong' => $this->getProgramme($moreThanTwoYears, $radioProgramme, $radioTitle, $radioSynopses, $radioImage, $radioMasterBrand, true, 'audio'),
            'radioEpisodeWithNoImage' => $this->getProgramme($moreThanTwoYears, $radioProgramme, $radioTitle, $radioSynopses, $radioImage, $radioMasterBrand, true, 'audio', false),
            'videoClip' => $videoClip,
            'radioClip' => $radioClip,
            'brand' => $this->getBrand($programme->getTitle(), $masterBrand, $synopses, $image, true, true),
            'brandWithNoImage' => $this->getBrand($programme->getTitle(), $masterBrand, $synopses, $image, false, false),
            'radioBrand' => $this->getBrand($radioProgramme->getTitle(), $radioMasterBrand, $radioSynopses, $radioImage, true, true),
            'radioBrandWithNoImage' => $this->getBrand($radioProgramme->getTitle(), $radioMasterBrand, $radioSynopses, $radioImage, true, false),
            'tvService' => $tvService,
            'radioService' => $radioService,
        ]);
    }

    private function getProgramme(
        $streamableUntil,
        $parent,
        $title,
        $synopses,
        $image,
        $masterBrand,
        $isStreamable = true,
        $mediaType = 'audio_video',
        $showImage = true
    ) {
        if ($showImage) {
            return EpisodeBuilder::anyTVEpisode()->with([
                'streamableFrom' => Date::create(),
                'streamableUntil' => $streamableUntil,
                'isStreamable' => $isStreamable,
                'title' => $title,
                'mediaType' => $mediaType,
                'image' => $image,
                'parent' => $parent,
                'synopses' => $synopses,
                'masterBrand' => $masterBrand,
            ])->build();
        }

        return EpisodeBuilder::anyTVEpisode()->with([
            'streamableFrom' => Date::create(),
            'streamableUntil' => $streamableUntil,
            'isStreamable' => $isStreamable,
            'title' => $title,
            'mediaType' => $mediaType,
            'parent' => $parent,
            'synopses' => $synopses,
            'masterBrand' => $masterBrand,
        ])->build();
    }

    private function getBrand(
        $title,
        $masterBrand,
        $synopses,
        $image,
        $isStreamable = true,
        $showImage = true
    ) {
        if ($showImage) {
            return BrandBuilder::any()->with([
                'isStreamable' => $isStreamable,
                'title' => $title,
                'image' => $image,
                'synopses' => $synopses,
                'masterBrand' => $masterBrand,
                'availableEpisodesCount' => 100,
            ])->build();
        }

        return BrandBuilder::any()->with([
            'isStreamable' => $isStreamable,
            'title' => $title,
            'synopses' => $synopses,
            'masterBrand' => $masterBrand,
        ])->build();
    }
}
