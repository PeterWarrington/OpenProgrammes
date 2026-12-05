<?php
declare(strict_types = 1);
namespace App\Controller\FindByPid;

use App\Catalogue\GroupMembers;
use App\Controller\BaseController;
use BBC\ProgrammesPagesService\Domain\Entity\Collection;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;

/**
 * A COLLECTION'S OWN PAGE.
 *
 * ===================== WHY THIS MATTERED ==================================
 *
 * It rendered `find_by_pid/example_entity.html.twig` - the upstream
 * placeholder whose heading is literally "It Lives!" - and a collection is
 * LINKED FROM EVERY EPISODE AND CLIP that is in one: the "Featured in..."
 * box on both pages is `GroupsService::findByCoreEntityMembership($x,
 * 'Collection')`, and every card in it pointed here. So this was not a
 * forgotten corner, it was a dead end a reader reaches by clicking the thing
 * the box exists to advertise.
 *
 * ===================== WHY NOT TlecController =============================
 *
 * The same reason the series page is not: a collection's content is the list
 * of things in it. The brand page would bring the DsAmen availability map,
 * fifteen injected services and five external APIs to render a list this
 * controller gets in two queries. See the note at the top of
 * SeriesController, which settled this.
 *
 * ===================== MEMBERSHIP IS NOT PARENTAGE ========================
 *
 * The one fact that shapes this controller. What is in a collection is
 * `membership` rows (`member_core_entity_id`), NOT `core_entity.parent_id`,
 * so an episode can be in a collection without moving out of its series.
 * `findEpisodeGuideChildren()` would therefore answer nothing at all here,
 * and `App\Catalogue\GroupMembers` exists because the pinned package can only
 * answer this question the other way round.
 *
 * ===================== AND WHY IT IS AN EDITING SURFACE ===================
 *
 * `find_by_pid` is in App\Admin\Wysiwyg\SurfaceRegistry, so
 * /admin/edit/programmes/<a collection pid> was already being rendered - at
 * the placeholder, which had nothing marked up on it, and `collection` was
 * therefore false in PROGRAMME_SURFACES so /admin/programmes/{id} sent
 * authors to the settings form. The template is marked up now, the flag is
 * true, and the consequence worth having is that A COLLECTION'S CONTENTS ARE
 * EDITABLE ON ITS PAGE - which a gallery's already were and a collection's
 * were not.
 */
class CollectionController extends BaseController
{
    public function __invoke(
        Collection $collection,
        GroupMembers $groupMembers,
        CoreEntitiesService $coreEntitiesService
    ) {
        $this->setIstatsProgsPageType('collections_show');
        $this->setContextAndPreloadBranding($collection);

        $pids = $groupMembers->pidsOf($collection);
        // `findByPids` keys its answer by pid and keeps the order it was
        // given, so the page shows the collection's own order. `array_values`
        // because the template only ever iterates it.
        $members = $pids ? array_values($coreEntitiesService->findByPids($pids, 'Programme')) : [];

        $this->overridenDescription = $collection->getShortSynopsis();

        return $this->renderWithChrome('find_by_pid/group.html.twig', [
            'group' => $collection,
            'members' => $members,
            // The words on the page and in the editing affordance. A
            // collection and a season are the same page - see the note in the
            // template - and this is the whole of the difference.
            'contentsLabel' => 'In this collection',
        ]);
    }
}
