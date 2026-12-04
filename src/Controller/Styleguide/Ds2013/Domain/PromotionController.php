<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Domain;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use BBC\ProgrammesPagesService\Service\PromotionsService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

class PromotionController extends BaseController
{
    use DemoData;

    /** The demo catalogue's TV programme. See src/Seed/CatalogueSeeder.php. */
    private const CONTEXT = 'b006q2x0';

    public function __invoke(
        ProgrammesService $programmesService,
        CoreEntitiesService $coreEntitiesService,
        PromotionsService $promotionsService,
        ServicesService $servicesService,
        Request $request
    ) {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        $context = $coreEntitiesService->findByPidFull(new Pid(self::CONTEXT));
        $promotions = $context === null
            ? []
            : $promotionsService->findActivePromotionsByContext($context, 1);

        if (!$promotions) {
            return $this->renderWithoutDemoData(
                'Promotions',
                'a programme with an active featured item on it'
            );
        }

        return $this->renderWithChrome('styleguide/ds2013/domain/promotion.html.twig', [
            'promotion' => $promotions[0],
        ]);
    }
}
