<?php
declare(strict_types=1);

namespace App\Controller;

use App\Catalogue\SiteCatalogue;
use BBC\ProgrammesPagesService\Domain\Entity\Group;
use BBC\ProgrammesPagesService\Domain\Entity\Programme;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\GroupsService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /programmes/{pid}/collections: the collections an editor made inside a
 * programme, at any depth. The programme nav links here only when there is
 * at least one (App\Branding\BrandingPlaceholderResolver::availableSections),
 * so an empty list is a 404 rather than a page that says "none".
 */
class CollectionsController extends BaseController
{
    public function __invoke(Programme $programme, SiteCatalogue $catalogue, GroupsService $groups)
    {
        $collections = [];
        foreach ($catalogue->collectionPidsWithin($programme->getDbId()) as $pid) {
            $collection = $groups->findByPidFull(new Pid($pid), 'Collection');
            if ($collection instanceof Group) {
                $collections[] = $collection;
            }
        }

        if ($collections === []) {
            throw new NotFoundHttpException('No collections in this programme.');
        }

        $this->setContextAndPreloadBranding($programme);

        return $this->renderWithChrome('collections/index.html.twig', [
            'programme' => $programme,
            'collections' => $collections,
        ]);
    }
}
