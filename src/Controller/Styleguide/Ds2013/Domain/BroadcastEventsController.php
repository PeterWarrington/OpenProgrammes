<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Domain;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CollapsedBroadcastsService;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

class BroadcastEventsController extends BaseController
{
    use DemoData;

    /** The demo catalogue's two programmes. See src/Seed/CatalogueSeeder.php. */
    private const TV_PROGRAMME = 'b006q2x0';
    private const RADIO_PROGRAMME = 'b006qpgr';

    public function __invoke(
        CollapsedBroadcastsService $collapsedBroadcastService,
        CoreEntitiesService $coreEntitiesService,
        Request $request,
        ServicesService $servicesService
    ) {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        $television = $this->pastBroadcast($collapsedBroadcastService, $coreEntitiesService, self::TV_PROGRAMME);
        $radio = $this->pastBroadcast($collapsedBroadcastService, $coreEntitiesService, self::RADIO_PROGRAMME);

        // A broadcast event is "this was on, on this channel, at this time",
        // so a catalogue with nothing that has ever been broadcast has
        // nothing for this page to draw.
        if ($television === null || $radio === null) {
            return $this->renderWithoutDemoData(
                'Broadcast events',
                'a television programme and a radio programme that have each been broadcast at '
                . 'least once in the past'
            );
        }

        return $this->renderWithChrome('styleguide/ds2013/domain/broadcast_event.html.twig', [
            'collapsedBroadcastOfEastenders' => $television,
            'collapsedBroadcastOfWorldServiceNews' => $radio,
        ]);
    }

    private function pastBroadcast(
        CollapsedBroadcastsService $collapsedBroadcastService,
        CoreEntitiesService $coreEntitiesService,
        string $pid
    ) {
        $programme = $coreEntitiesService->findByPidFull(new Pid($pid));
        if ($programme === null) {
            return null;
        }

        $broadcasts = $collapsedBroadcastService
            ->findPastByProgrammeWithFullServicesOfNetworksList($programme, 1);

        return $broadcasts[0] ?? null;
    }
}
