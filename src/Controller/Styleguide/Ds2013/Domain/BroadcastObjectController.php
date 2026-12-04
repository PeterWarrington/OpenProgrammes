<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Domain;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use App\Seed\CatalogueSeeder;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use BBC\ProgrammesPagesService\Service\BroadcastsService;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Cake\Chronos\Chronos;
use Symfony\Component\HttpFoundation\Request;

class BroadcastObjectController extends BaseController
{
    use DemoData;

    public function __invoke(
        BroadcastsService $broadcastService,
        CoreEntitiesService $coreEntitiesService,
        ServicesService $servicesService,
        Request $request
    ) {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        // The sids and service pids come from App\Seed\CatalogueSeeder, which
        // is also where the 17:00-18:30 slot on every seeded day comes from -
        // this page wants a future broadcast, a past one and one on air now,
        // and a single "on now" row would expire an hour after the seed ran.
        //
        // The channels themselves are in the DEFAULT seed; the broadcasts are
        // only in --demo. So the usual way this page has nothing to show is a
        // catalogue with channels and no schedule.
        $start = Chronos::createFromTime(17, 00, 00);
        $end = Chronos::createFromTime(18, 30, 00);

        $service = $servicesService->findByPidFull(new Pid(CatalogueSeeder::TV_SERVICE_PID));
        $radioService = $servicesService->findByPidFull(new Pid(CatalogueSeeder::RADIO_SERVICE_PID));

        if ($service === null || $radioService === null) {
            return $this->renderWithoutDemoData(
                'Broadcast objects',
                'a television channel and a radio channel. Even the default seed has both, so '
                . 'this catalogue has not been seeded at all'
            );
        }

        $broadcast = $broadcastService->findByServiceAndDateRange(
            new Sid(CatalogueSeeder::TV_SID),
            $start->addDay(),
            $end->addDay()
        );
        $pastBroadcast = $broadcastService->findByServiceAndDateRange(
            new Sid(CatalogueSeeder::TV_SID),
            $start->subDay(),
            $end->subDay()
        );
        $radioBroadcast = $broadcastService->findByServiceAndDateRange(
            new Sid(CatalogueSeeder::RADIO_SID),
            $start->addDay(),
            $end->addDay()
        );
        $pastRadioBroadcast = $broadcastService->findByServiceAndDateRange(
            new Sid(CatalogueSeeder::RADIO_SID),
            $start->subDay(),
            $end->subDay()
        );

        $liveBroadcast = $broadcastService->findOnNowByService($service);
        $liveRadioBroadcast = $broadcastService->findOnNowByService($radioService);

        if (!$broadcast || !$pastBroadcast || !$radioBroadcast || !$pastRadioBroadcast) {
            return $this->renderWithoutDemoData(
                'Broadcast objects',
                'a schedule on both channels - specifically something broadcast between 17:00 '
                . 'and 18:30 both yesterday and tomorrow, which is what this page asks for'
            );
        }

        return $this->renderWithChrome('styleguide/ds2013/domain/broadcast_object.html.twig', [
            'broadcast' => $broadcast[0],
            'pastBroadcast' => $pastBroadcast[0],
            'liveBroadcast' => $liveBroadcast,
            'radioBroadcast' => $radioBroadcast[0],
            'pastRadioBroadcast' => $pastRadioBroadcast[0],
            'liveRadioBroadcast' => $liveRadioBroadcast,
        ]);
    }
}
