<?php
declare(strict_types = 1);

namespace App\Controller\Styleguide\Ds2013\Utilities;

use App\Builders\CollapsedBroadcastBuilder;
use App\Builders\ServiceBuilder;
use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use App\Seed\CatalogueSeeder;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use Symfony\Component\HttpFoundation\Request;

/**
 * The play button, on real cards.
 *
 * ===================== THE PID COLLISION THAT USED TO BE HERE =============
 *
 * This page used to want one pid to be a programme ITEM while the credits
 * page wanted the same pid to be a CONTAINER it could aggregate credits
 * from. Only one could hold, the catalogue favoured credits, and this page
 * 500'd permanently as a documented known fault. Both now take what they
 * need from the demo programme - the container for credits, its first episode
 * here - and nothing is in conflict.
 */
class CtaInSituController extends BaseController
{
    use DemoData;

    /** The demo catalogue. See src/Seed/CatalogueSeeder.php. */
    private const TV_CLIP = 'p0170bpd';
    private const AUDIO_CLIP = 'p017w3h4';
    private const TV_EPISODE = 'p3000010';
    private const AUDIO_EPISODE = 'p3000020';
    /** An AUDIO episode on a TELEVISION channel: the awkward combination. */
    private const TV_AUDIO_EPISODE = 'b0bfz5k0';

    public function __invoke(Request $request, CoreEntitiesService $coreEntitiesService)
    {
        $this->applyBranding($request, $coreEntitiesService);

        $wanted = [
            'tvClip' => self::TV_CLIP,
            'audioClip' => self::AUDIO_CLIP,
            'tvEpisode' => self::TV_EPISODE,
            'audioEpisode' => self::AUDIO_EPISODE,
            'tvAudioEpisode' => self::TV_AUDIO_EPISODE,
        ];

        $found = [];
        foreach ($wanted as $name => $pid) {
            $found[$name] = $coreEntitiesService->findByPidFull(new Pid($pid));
            if ($found[$name] === null) {
                return $this->renderWithoutDemoData(
                    'In-situ CTAs',
                    'a television programme and a radio programme, each with an available '
                    . 'episode and a clip, plus a gallery and a collection'
                );
            }
        }

        $gallery = $coreEntitiesService->findByPidFull(new Pid('p019kj0y'));
        $collection = $coreEntitiesService->findByPidFull(new Pid('p03f6313'));
        if ($gallery === null || $collection === null) {
            return $this->renderWithoutDemoData(
                'In-situ CTAs',
                'a gallery and a collection, as well as the programmes'
            );
        }

        // Sids from the seeded catalogue. Nothing is looked up by them here -
        // they reach App\DsShared\Helpers\LiveBroadcastHelper, which maps a
        // sid to the live-stream destination it can be watched at. This
        // application has no live-stream destination, so the live CTA renders
        // with an empty href, which is what the component does on a real page
        // too.
        $radioServices = [ServiceBuilder::any()->with(['sid' => new Sid(CatalogueSeeder::RADIO_SID)])->build()];
        $tvServices = [ServiceBuilder::any()->with(['sid' => new Sid(CatalogueSeeder::TV_SID)])->build()];
        $radioCollapsedBroadcast = CollapsedBroadcastBuilder::anyLive()
            ->with(['isBlanked' => false, 'services' => $radioServices, 'programmeItem' => $found['audioEpisode']])
            ->build();
        $tvCollapsedBroadcast = CollapsedBroadcastBuilder::anyLive()
            ->with(['isBlanked' => false, 'services' => $tvServices, 'programmeItem' => $found['tvEpisode']])
            ->build();

        return $this->renderWithChrome(
            'styleguide/ds2013/Utilities/cta_in_situ.html.twig',
            $found + [
                'radioCollapsedBroadcast' => $radioCollapsedBroadcast,
                'tvCollapsedBroadcast' => $tvCollapsedBroadcast,
                'gallery' => $gallery,
                'collection' => $collection,
            ]
        );
    }
}
