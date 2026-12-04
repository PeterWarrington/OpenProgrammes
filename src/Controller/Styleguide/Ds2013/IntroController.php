<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013;

use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

class IntroController extends BaseController
{
    use DemoData;

    public function __invoke(Request $request, CoreEntitiesService $coreEntitiesService, ServicesService $servicesService)
    {
        $this->applyBranding($request, $coreEntitiesService, $servicesService);
        return $this->renderWithChrome('styleguide/ds2013/intro.html.twig');
    }
}
