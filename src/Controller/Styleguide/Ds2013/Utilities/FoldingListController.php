<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Utilities;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use App\Seed\CatalogueSeeder;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CollapsedBroadcastsService;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Cake\Chronos\Chronos;
use Symfony\Component\HttpFoundation\Request;

class FoldingListController extends BaseController
{
    use DemoData;

    public function __invoke(
        CollapsedBroadcastsService $collapsedBroadcastService,
        CoreEntitiesService $coreEntitiesService,
        Request $request,
        ServicesService $servicesService
    ) {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        // The date list is the schedule page's date picker, so it is about a
        // SERVICE rather than about a programme. The default seed has one, so
        // this page works without --demo.
        $service = $servicesService->findByPidFull(new Pid(CatalogueSeeder::TV_SERVICE_PID));
        if ($service === null) {
            return $this->renderWithoutDemoData(
                'Date list',
                'a television channel. Even the default seed has one, so this catalogue has not '
                . 'been seeded at all'
            );
        }

        return $this->renderWithChrome('styleguide/ds2013/utilities/foldingList.html.twig', [
            'date' => new Chronos('now'),
            'service' => $service,
        ]);
    }
}
