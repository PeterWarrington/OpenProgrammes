<?php
declare(strict_types=1);

namespace App\Controller\Styleguide\Ds2013\Domain;

use App\Builders\GalleryBuilder;
use App\Builders\ImageBuilder;
use App\Controller\BaseController;
use App\Controller\Styleguide\DemoData;
use App\Ds2013\PresenterFactory;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CollapsedBroadcastsService;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

class GalleryController extends BaseController
{
    use DemoData;

    public function __invoke(
        CollapsedBroadcastsService $collapsedBroadcastService,
        CoreEntitiesService $coreEntitiesService,
        Request $request,
        ServicesService $servicesService,
        PresenterFactory $presenterFactory
    ) {

        $this->applyBranding($request, $coreEntitiesService, $servicesService);

        $gallery = $this->createGallery();

        return $this->renderWithChrome('styleguide/ds2013/domain/gallery.html.twig', [
            'gallery' => $gallery,
        ]);
    }

    public function createGallery()
    {
        $image = ImageBuilder::anyWithPid('p01bz8pr')->build();
        return GalleryBuilder::any()->with([
            'pid' => new Pid('b006q2x0'),
            'image' => $image,
        ])->build();
    }
}
