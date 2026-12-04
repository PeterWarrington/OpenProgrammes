<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Utilities;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\ContributionsService;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ProgrammesAggregationService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

class CreditsController extends BaseController
{
    use DemoData;

    /**
     * The demo catalogue's TV programme, which carries credits on its first
     * episode. See src/Seed/CatalogueSeeder.php.
     *
     * It used to be a pid of its own, which collided with the CTA page's need
     * for the SAME pid to be a programme ITEM - only one could hold, and the
     * CTA page 500'd permanently as a result. Both now point at the demo
     * programme and its episode, and nothing is in conflict.
     */
    private const CONTAINER = 'b006q2x0';

    public function __invoke(
        ProgrammesService $programmesService,
        ProgrammesAggregationService $programmeAggregationService,
        ContributionsService $contributionsService,
        Request $request,
        ServicesService $servicesService,
        CoreEntitiesService $coreEntitiesService
    ) {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        $programme = $programmesService->findByPid(new Pid(self::CONTAINER));
        $episodes = $programme === null
            ? []
            : $programmeAggregationService->findStreamableOnDemandEpisodes($programme);

        $contributions = [];
        if ($episodes && $episodes[0]->getContributionsCount() > 0) {
            $contributions = $contributionsService->findByContributionToProgramme($episodes[0], 4);
        }

        if (!$contributions) {
            return $this->renderWithoutDemoData(
                'Credits',
                'a programme with an available episode that has people credited on it'
            );
        }

        return $this->renderWithChrome('styleguide/ds2013/utilities/credits.html.twig', [
            'contributions' => $contributions,
        ]);
    }
}
