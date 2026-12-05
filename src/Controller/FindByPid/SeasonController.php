<?php
declare(strict_types = 1);
namespace App\Controller\FindByPid;

use App\Catalogue\GroupMembers;
use App\Controller\BaseController;
use BBC\ProgrammesPagesService\Domain\Entity\Season;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;

/**
 * A SEASON'S OWN PAGE.
 *
 * ===================== IT IS THE COLLECTION PAGE ==========================
 *
 * Both render `find_by_pid/group.html.twig`, and that is deliberate rather
 * than lazy. A collection and a season are both `Group`s whose content is
 * their `membership` rows; the page that answers "what is in this, and where
 * does it sit" is the same page, and the only difference a reader can see is
 * the sentence above the list. Two templates would be two renderers of one
 * thing, which is the defect this fork's editor exists to remove (principle 2
 * in AGENTS_README_PLAN.md).
 *
 * So the difference lives here, in one string, and everything else - the
 * masthead, the description, the picture, the contents list, the editing
 * regions - is shared.
 *
 * The thing a season is FOR is spanning programmes: "Shakespeare on Lantern",
 * holding one brand, two episodes of something else and a clip. That is why
 * its contents are membership and not children, and why the list is rendered
 * with the default `tleo::ancestry:item` title format, which says which
 * programme each member came from.
 *
 * ===================== WHAT IT REPLACED ===================================
 *
 * `find_by_pid/example_entity.html.twig`, the upstream placeholder that
 * renders "It Lives!" and a pid. A season was reachable from the catalogue
 * tree and from the programme list, and `season` was false in
 * App\Admin\Wysiwyg\SurfaceRegistry's PROGRAMME_SURFACES, so an author
 * opening one got the settings form. It is true now.
 */
class SeasonController extends BaseController
{
    public function __invoke(
        Season $season,
        GroupMembers $groupMembers,
        CoreEntitiesService $coreEntitiesService
    ) {
        $this->setIstatsProgsPageType('seasons_show');
        $this->setContextAndPreloadBranding($season);

        $pids = $groupMembers->pidsOf($season);
        $members = $pids ? array_values($coreEntitiesService->findByPids($pids, 'Programme')) : [];

        $this->overridenDescription = $season->getShortSynopsis();

        return $this->renderWithChrome('find_by_pid/group.html.twig', [
            'group' => $season,
            'members' => $members,
            'contentsLabel' => 'In this season',
        ]);
    }
}
