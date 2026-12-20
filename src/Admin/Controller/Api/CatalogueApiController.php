<?php
declare(strict_types = 1);

namespace App\Admin\Controller\Api;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Wysiwyg\ProgrammeCacheReset;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contribution;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contributor;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CreditRole;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Gallery;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Group;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Membership;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Programme;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Promotion;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Series;
use DateTime;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the editing surface asks the CATALOGUE: search for a thing, browse the
 * tree, add a featured item, add an episode.
 *
 * ===================== WHY IT IS NOT IN InlineApiController ===============
 *
 * That controller's `choices()` has a docblock saying it is "deliberately the
 * only choices call", because "a chooser that offers programmes, services and
 * master brands from one endpoint is a database browser, and the whole
 * argument of this wave is that a person editing a page should not be shown
 * one."
 *
 * That argument was right about the SHAPE and wrong about the conclusion, and
 * the difference is worth stating because it is the whole of this wave:
 *
 *   A LIST is a database browser. Four hundred programmes in a <select>,
 *   ordered by something nobody can see, is a screen that makes the person
 *   do the computer's job.
 *
 *   A SEARCH is not. Typing three letters and getting five answers, each
 *   showing where it sits in the catalogue, is answering a question - and
 *   there is no way to re-parent an episode, point a featured item at a
 *   programme, or credit a person without naming something that is not on
 *   the page in front of you.
 *
 * So these endpoints exist, they NEVER return everything (see
 * `CatalogueQueries::PICKER_LIMIT`), and every one of them says whether its
 * answer was capped so the UI can tell the person to type more rather than
 * letting them believe the thing they want is absent.
 *
 * ===================== CREATION IS CONTEXTUAL ============================
 *
 * `promotion()` and `episode()` do not take a parent or a context as a
 * question to be answered. They take it from WHERE THE AUTHOR IS STANDING -
 * the programme whose page they have open - which is the design decision this
 * wave is built on (docs/admin-editing-design.md, section 1). The client
 * sends the subject the page already declared; there is nothing to pick.
 *
 * ===================== PROTECTION ========================================
 *
 * Under `/admin`, so App\Admin\Security\AdminFirewallSubscriber refused
 * anybody unauthenticated before the router ran. CSRF is checked here by hand
 * on every mutation - `Form::handle()` cannot do it for a JSON body - against
 * `X-CSRF-Token` or a `_token` member. The GETs are reads and do not need it.
 */
class CatalogueApiController extends AdminJsonController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            ProgrammeCacheReset::class,
        ]);
    }

    /**
     * Search the catalogue.
     *
     *     GET /admin/api/catalogue/search?for=promotion-target&q=brambl
     *
     * `for` names the JOB, not the table, and the job decides which types are
     * offered and whether a subtree has to be excluded. Keeping the scoping
     * decision HERE rather than letting the client pass a type list is what
     * stops a picker from quietly offering an invalid target: the client can
     * ask the wrong question and still cannot get a wrong answer.
     */
    public function search(Request $request): JsonResponse
    {
        $for = (string) $request->query->get('for', 'programme');
        $query = (string) $request->query->get('q', '');
        $exclude = $this->intOrNull($request->query->get('exclude'));
        $recent = $this->idList((string) $request->query->get('recent', ''));

        /** @var CatalogueQueries $catalogue */
        $catalogue = $this->catalogue();

        switch ($for) {
            // What a featured item points at: anything in the catalogue that
            // has a page of its own. No subtree exclusion - a brand MAY
            // feature its own episode, and often does.
            case 'promotion-target':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    array_keys(CatalogueQueries::ENTITY_TYPES),
                    $query,
                    null,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));

            // Where a programme belongs. Containers only, and never itself or
            // anything beneath it - that is the cycle.
            case 'parent':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    CatalogueQueries::CONTAINER_TYPES,
                    $query,
                    $exclude,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));

            // Which show a new podcast episode goes into. Brands and series
            // that are OFFERED AS A PODCAST, and nothing else: picking a
            // show that has no feed would produce an episode that is
            // published and not in any feed, which is the exact failure the
            // quick-add exists to remove. A collection is podcastable too
            // and is deliberately absent - it is a Group, so an episode
            // cannot be its child.
            case 'podcast-show':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    ['brand', 'series'],
                    $query,
                    null,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent,
                    true
                )));

            // A clip, for the clip reference on a content block.
            case 'clip':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    ['clip'],
                    $query,
                    null,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));

            case 'gallery':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    ['gallery'],
                    $query,
                    null,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));

            // What can go INTO a collection: programmes, not containers of
            // them. Membership, not parentage - see the admin_members route.
            case 'member':
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    ['episode', 'clip', 'series', 'brand'],
                    $query,
                    $exclude,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));

            // What the front page can feature (/admin/homepage).
            case 'article':
                $answer = $catalogue->searchPublishedArticles($query);
                $results = [];
                foreach ($answer['rows'] as $row) {
                    $results[] = [
                        'id' => (string) $row['content_id'],
                        'pid' => '',
                        'type' => 'article',
                        'typeLabel' => 'Article',
                        'title' => (string) $row['title'],
                        'path' => (string) ($row['programme_title'] ?? ''),
                        'embargoed' => false,
                        'editUrl' => $this->generateUrl('admin_document_edit', ['id' => (int) $row['document_id']]),
                    ];
                }

                return $this->json($this->capped($answer, $results));

            case 'picture':
                return $this->json($this->pictureAnswer($catalogue->searchImages($query)));

            case 'person':
                return $this->json($this->personAnswer($catalogue->searchContributors($query)));

            case 'service':
                return $this->json($this->serviceAnswer($catalogue->searchServices($query)));

            case 'version':
                return $this->json($this->versionAnswer(
                    $catalogue->searchVersions($query, $this->intOrNull($request->query->get('item')))
                ));

            case 'programme':
            default:
                return $this->json($this->entityAnswer($catalogue->searchCoreEntities(
                    array_keys(CatalogueQueries::ENTITY_TYPES),
                    $query,
                    $exclude,
                    CatalogueQueries::PICKER_LIMIT,
                    $recent
                )));
        }
    }

    /**
     * One level of the catalogue tree.
     *
     *     GET /admin/api/catalogue/tree           the top-level programmes
     *     GET /admin/api/catalogue/tree?parent=45 what is inside one
     *
     * Lazy, a level at a time, because the whole tree is the catalogue. Each
     * node carries `editUrl` - its own editing surface - so the tree is a way
     * of GETTING somewhere, which is the point of it: "where does this
     * belong" becomes something you can see rather than something you assert
     * in a field (docs/admin-editing-design.md, section 3).
     */
    public function tree(Request $request): JsonResponse
    {
        $parent = $this->intOrNull($request->query->get('parent'));
        $rows = $this->catalogue()->childrenOf($parent);

        $nodes = [];
        foreach ($rows as $row) {
            $nodes[] = $this->treeNode($row);
        }

        $crumbs = [];
        if ($parent !== null) {
            $row = $this->catalogue()->coreEntity($parent);
            if ($row !== null) {
                $crumbs = $this->breadcrumbs($row);
            }
        }

        return $this->json(['nodes' => $nodes, 'parent' => $parent, 'crumbs' => $crumbs]);
    }

    /**
     * What is on a programme's page that this wave can edit: its featured
     * items and its children.
     *
     *     GET /admin/api/catalogue/programme/{id}
     *
     * The client already has the page - it is looking at it. What it does not
     * have is the stored values BEHIND the page: a featured item's weighting,
     * whether it cascades, which picture it points at. This is that, and it
     * is why the inspector can show a card's settings without the public
     * template having had to render any of them into the markup.
     */
    public function programme(int $id): JsonResponse
    {
        $row = $this->catalogue()->coreEntity($id);
        if ($row === null) {
            return $this->json(['error' => 'That is no longer in the catalogue.'], Response::HTTP_NOT_FOUND);
        }

        $promotions = [];
        foreach ($this->catalogue()->promotionsFor($id) as $promotion) {
            $promotions[] = $this->promotionCard($promotion);
        }

        $children = [];
        foreach ($this->catalogue()->childrenFor($id) as $child) {
            $children[] = $this->treeNode($child);
        }

        // MEMBERSHIP, NOT PARENTAGE: a gallery's pictures and a collection's
        // programmes are `membership` rows, and `children` above is
        // `core_entity.parent_id`. A gallery can have both, and they are
        // different lists shown in different places - so they are two
        // members of this answer and not one merged list.
        $isGroup = in_array((string) $row['type'], ['gallery', 'collection', 'season', 'franchise'], true);

        return $this->json([
            'programme' => [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'type' => (string) $row['type'],
                'typeLabel' => CatalogueQueries::ENTITY_TYPES[(string) $row['type']] ?? (string) $row['type'],
                'title' => (string) $row['title'],
                'promotionsCount' => (int) $row['promotions_count'],
                // Which child types it makes sense to add HERE. A brand takes
                // a series or an episode; a series takes an episode. Decided
                // server-side for the same reason the search scoping is:
                // the client cannot then offer something that will be
                // refused.
                'accepts' => $this->childTypesFor((string) $row['type']),
                'crumbs' => $this->breadcrumbs($row),
                'contributionsCount' => (int) $row['contributions_count'],
                // Whether this thing HAS members at all, which decides
                // whether the surface offers the panel. A brand does not: its
                // episodes are children.
                'hasMembers' => $isGroup,
                'membersAre' => (string) $row['type'] === 'gallery' ? 'picture' : 'member',
                // Can it be moved, and does it have a parent now? A brand
                // with no parent is top-level and `childTypesFor()` has
                // nothing that contains one, so the panel says so.
                'parent' => $row['parent_id'] === null ? null : [
                    'id' => (int) $row['parent_id'],
                    'title' => (string) ($row['parent_title'] ?? ''),
                ],
                // THE DESCRIPTION AS STORED, which is not what the page
                // shows. A map renders the synopsis through
                // App\DsShared\Utilities\Synopsis with a length limit, and
                // over that limit it renders the SHORT one and the long one
                // together behind a "Show more" toggle. So the text on the
                // page is two texts and some furniture, and the editing
                // surface cannot read the field back out of it - which is
                // exactly the case this endpoint exists for.
                'description' => (string) ($row['long_synopsis'] ?? ''),
                // The picture this programme is stored as pointing at, or
                // null - which is NOT the same as the page showing none. A
                // blank `image_id` inherits the parent's, and a reader sees
                // that one; the panel has to say so or "no picture" reads as
                // a fault.
                'picture' => $this->pictureCard($this->intOrNull($row['image_id'] ?? null)),
                'inheritsPicture' => $row['image_id'] === null && $row['parent_id'] !== null,
            ],
            'promotions' => $promotions,
            'children' => $children,
            'credits' => $this->creditList($id),
            'members' => $isGroup ? $this->memberList($id) : [],
            // The shared `credit_role` vocabulary. Sent with the page rather
            // than searched, because it is a closed list of a few dozen words
            // and is not editable here - the same reason the form screen
            // offers it as a select and the contributor as a picker.
            'roles' => $this->catalogue()->creditRoleChoices(),
        ]);
    }

    /**
     * Add, change, reorder or remove a featured item.
     *
     *     POST /admin/api/catalogue/promotion
     *
     * ===================== THE WORKED EXAMPLE ============================
     *
     * This is section 6 of docs/admin-editing-design.md and the reason the
     * rest of this controller has the shape it has. To the author it is
     * "placing a block": click the add affordance in the promotions region,
     * fill in a headline, pick a picture, search for where it goes, and the
     * card appears on the page. Internally it is none of those things - it is
     * a `promotion` row - and the decision recorded in section 5 is that it
     * STAYS none of those things:
     *
     *   "the promotion entity on programme pages will be separate but edited
     *    in the wysiwyg programme root editor"
     *
     * So there is no shared persistence adapter between this and the
     * `Promotions` content block in an article. They are two code paths that
     * look and feel identical to the author, and the consistency job is in
     * the inspector - same fields, same card, same wording - not in the
     * architecture. A shared adapter would have to generalise over a JSON
     * payload in `admin_document_block` and a row with eleven columns and two
     * nullable foreign keys, and the generalisation would be bigger and
     * leakier than either.
     *
     * ===================== THE THREE THINGS THAT BITE ====================
     *
     *   1. `promotions_count` IS DENORMALISED and is what the programme page
     *      checks before rendering the panel at all. So every branch below
     *      ends at `save()`, which flushes and then runs
     *      Denormaliser::refresh() on the CONTEXT's id - not the promotion's,
     *      which is not a core entity and has no counters.
     *   2. On a DELETE the row is gone, so the former context is what needs
     *      recounting, and it is read BEFORE the remove.
     *   3. `cache.programmes` holds mapped domain objects for 120 seconds, so
     *      without ProgrammeCacheReset the author adds a featured item, looks
     *      at the public page and does not see it for up to two minutes.
     *
     * ===================== WEIGHTING ASCENDING ===========================
     *
     * `PromotionRepository::findActivePromotionsByContext()` orders by
     * `promotion.weighting ASC`, so a LOWER weighting sorts FIRST. Every
     * weighting this writes is therefore ascending in display order, and a
     * new item is given a weighting past the end so that adding one does not
     * reshuffle what is already there. (The form screen's help text said
     * "Higher sorts first", which was simply wrong; it is corrected.)
     */
    public function promotion(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            switch ((string) ($body['action'] ?? 'create')) {
                case 'create':
                    return $this->json($this->createPromotion($body));
                case 'update':
                    return $this->json($this->updatePromotion($body));
                case 'delete':
                    return $this->json($this->deletePromotion($body));
                case 'reorder':
                    return $this->json($this->reorderPromotions($body));
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(
            ['error' => 'That is not something a featured item can be asked to do.'],
            Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * Add an episode (or a series, or a clip) to the programme the author is
     * standing on.
     *
     *     POST /admin/api/catalogue/child
     *
     * ===================== NO PARENT FIELD ===============================
     *
     * "An episode does not have a parent field. It belongs to a programme
     * because somebody added it to that programme." (section 1.) `parent` in
     * the body is the subject the PAGE declared, not something a person
     * chose, and it is checked against what that parent can actually contain
     * rather than trusted.
     *
     * ===================== THE FLUSH-ORDERING TRAP =======================
     *
     * `version.programme_item_id` is NOT NULL and Doctrine orders INSERTs
     * within one flush however its commit-order calculator likes, so creating
     * a programme item and a version together can put the version first and
     * fail hard. local/README.md records that Admin avoids this because the
     * SHAPE of the UI prevents it. This keeps that discipline exactly: it
     * creates the child, flushes, and creates NO version. A version is made
     * on the versions screen, by the screen that redirects to it.
     *
     * ===================== RAPID ENTRY ===================================
     *
     * `position` defaults to one past the highest among the parent's existing
     * children rather than being typed (section 9), so twelve episodes is
     * twelve titles and not twelve forms. The response carries `nextPosition`
     * so the client can keep the author in place and say what the next one
     * will be.
     */
    public function child(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            switch ((string) ($body['action'] ?? 'create')) {
                case 'create':
                    return $this->json($this->createChild($body));
                case 'reorder':
                    return $this->json($this->reorderChildren($body));
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(
            ['error' => 'That is not something this can be asked to do.'],
            Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * Credit somebody, or change who is credited.
     *
     *     POST /admin/api/catalogue/credit
     *
     * ===================== THREE FIELDS, AND THAT IS ALL =================
     *
     * A contribution has a CONTRIBUTOR, a CREDIT ROLE and a POSITION - plus
     * a character name for a dramatis-personae credit. The role comes from
     * the shared `credit_role` vocabulary and is NOT editable here, which is
     * why it is a select of what exists rather than a text field: a
     * catalogue with "Presenter", "presenter" and "Pres." in it is a
     * catalogue whose credits cannot be grouped.
     *
     * The contributor IS a picker - `for=person` - because the catalogue has
     * as many people in it as programmes and the alternative is the dropdown
     * this whole wave exists to remove. Somebody who is not in the catalogue
     * yet is added on the People screen, and the panel says so rather than
     * quietly creating a second "Nora Culpepper".
     *
     * `contributions_count` IS DENORMALISED and the public page checks it
     * before rendering the credits panel at all, so every branch ends at
     * save(), which flushes and then refreshes the count on the programme.
     *
     * @return JsonResponse
     */
    public function credit(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            switch ((string) ($body['action'] ?? 'create')) {
                case 'create':
                    return $this->json($this->createCredit($body));
                case 'delete':
                    return $this->json($this->deleteCredit($body));
                case 'reorder':
                    return $this->json($this->reorderCredits($body));
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(
            ['error' => 'That is not something a credit can be asked to do.'],
            Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * Put something in a gallery or a collection, or take it out.
     *
     *     POST /admin/api/catalogue/member
     *
     * ===================== MEMBERSHIP IS NOT PARENTAGE ===================
     *
     * This writes a `membership` row, which is a different thing from
     * `core_entity.parent_id` and is read by different queries
     * (ImageRepository::findByGroup, CoreEntityRepository::
     * findByCoreEntityMembership). A gallery whose pictures were added as
     * CHILDREN has a page and the page is empty, which is the worst of the
     * available outcomes and the reason the form screen exists at all.
     *
     * A GALLERY takes pictures and a COLLECTION takes programmes - the table
     * has a separate nullable column for each - so the server decides which
     * from the group it is given rather than offering both and warning. That
     * is the same reasoning as the picker's scoping: the client cannot ask
     * for the wrong one.
     *
     * Nothing denormalised depends on membership (no count, no ancestry), but
     * every write still goes through save() because that is the one place
     * that flushes, and a refresh that finds nothing to do costs one query
     * and is honest.
     */
    public function member(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            switch ((string) ($body['action'] ?? 'create')) {
                case 'create':
                    return $this->json($this->createMember($body));
                case 'delete':
                    return $this->json($this->deleteMember($body));
                case 'reorder':
                    return $this->json($this->reorderMembers($body));
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(
            ['error' => 'That is not something a member can be asked to do.'],
            Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * Move a programme to a different parent.
     *
     *     POST /admin/api/catalogue/parent
     *
     * ===================== THE ONE PLACE A PARENT IS A FIELD =============
     *
     * Section 1 of docs/admin-editing-design.md says an episode does not have
     * a parent field: it belongs to a programme because somebody added it to
     * that programme. That is about CREATION, and `/catalogue/child` keeps
     * it. Re-parenting is the other case the design doc names - "where a
     * picker is unavoidable, it searches; it never lists" - because the thing
     * being chosen is by definition not the page you are standing on.
     *
     * ===================== THREE THINGS THAT BITE =======================
     *
     *   1. THE CYCLE. A programme cannot be moved inside itself or inside
     *      anything beneath it. `for=parent&exclude=<id>` excludes the whole
     *      subtree with the same `ancestry NOT LIKE` exclusion
     *      containerChoices() has always used - and it is checked AGAIN here,
     *      because a search endpoint deciding what to offer is a convenience
     *      and the write is where safety has to be.
     *   2. THE TYPE. The editorial tree is not the schema's tree: a clip may
     *      sit under an episode, an episode may not. The check is the inverse
     *      of childTypesFor(), which is the same map the add menu is built
     *      from, so the two cannot disagree.
     *   3. ANCESTRY AND EVERY COUNTER ON BOTH SIDES. `setParent()` is one
     *      assignment; what follows is a recompute of ancestry and tleo_id
     *      for the whole subtree and of every aggregate count on the old
     *      parent's ancestors and the new parent's. Denormaliser::refresh()
     *      does that when it is handed BOTH parents and the entity - which is
     *      exactly what ProgrammeController::edit() does, and the reason this
     *      passes the same three ids.
     */
    public function parent(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            return $this->json($this->moveProgramme($body));
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    // =======================================================================
    // CREDITS
    // =======================================================================

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function createCredit(array $body): array
    {
        $programme = $this->coreEntity($this->intOrNull($body['programme'] ?? null), 'programme');

        $contributor = $this->em()->find(
            Contributor::class,
            $this->intOrNull($body['contributor'] ?? null) ?? 0
        );
        if (!$contributor instanceof Contributor) {
            throw new InvalidArgumentException(
                'That person is not in the catalogue. Add them under People first - a credit '
                . 'cannot invent somebody, because two spellings of one name is two people.'
            );
        }

        $role = $this->em()->find(CreditRole::class, $this->intOrNull($body['role'] ?? null) ?? 0);
        if (!$role instanceof CreditRole) {
            throw new InvalidArgumentException(
                'Choose what they are credited as. The roles are a shared vocabulary and are '
                . 'not editable here, deliberately.'
            );
        }

        $position = $this->intOrNull($body['position'] ?? null)
            ?? $this->catalogue()->nextContributionPosition((int) $programme->getId());

        $contribution = new Contribution(
            $this->pids()->generate('contribution'),
            $contributor,
            $role,
            $programme
        );
        $contribution->setPosition($position);
        $character = $this->plain((string) ($body['character'] ?? ''), 255);
        $contribution->setCharacterName($character === '' ? null : $character);

        $this->em()->persist($contribution);
        $report = $this->save([(int) $programme->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'credits' => $this->creditList((int) $programme->getId()),
            // The public page renders the credits panel only when
            // `contributions_count` is above zero, and the list itself is
            // drawn by ds2013('credits', ...) from the domain objects. Both
            // are the real template's work, so the page comes back.
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function deleteCredit(array $body): array
    {
        $contribution = $this->em()->find(
            Contribution::class,
            $this->intOrNull($body['credit'] ?? null) ?? 0
        );
        if (!$contribution instanceof Contribution) {
            throw new InvalidArgumentException('That credit has already gone.');
        }

        // Read BEFORE the remove: afterwards the row is gone and it is the
        // programme that needs its count recomputed.
        $owner = $contribution->getContributionToCoreEntity();
        $ownerId = $owner instanceof CoreEntity ? (int) $owner->getId() : 0;

        $this->em()->remove($contribution);
        $report = $this->save(array_filter([$ownerId]));
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'credits' => $ownerId ? $this->creditList($ownerId) : [],
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function reorderCredits(array $body): array
    {
        $programme = $this->coreEntity($this->intOrNull($body['programme'] ?? null), 'programme');
        $order = $body['order'] ?? [];
        if (!is_array($order) || $order === []) {
            throw new InvalidArgumentException('Nothing was reordered: no order was sent.');
        }

        $known = [];
        foreach ($this->catalogue()->contributionsFor((int) $programme->getId()) as $row) {
            $known[(int) $row['id']] = true;
        }

        $position = 1;
        $moved = 0;
        foreach ($order as $one) {
            $id = $this->intOrNull($one);
            if ($id === null || !isset($known[$id])) {
                throw new InvalidArgumentException(
                    'One of those is not a credit on this programme any more. Reload and try again.'
                );
            }
            $contribution = $this->em()->find(Contribution::class, $id);
            if ($contribution instanceof Contribution) {
                $contribution->setPosition($position);
                $moved++;
            }
            $position++;
        }

        $report = $this->save([(int) $programme->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'reordered' => $moved,
            'credits' => $this->creditList((int) $programme->getId()),
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @return array[]
     */
    private function creditList(int $coreEntityId): array
    {
        $credits = [];
        foreach ($this->catalogue()->contributionsFor($coreEntityId) as $row) {
            $credits[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'person' => (string) ($row['presentation_name'] ?: $row['contributor_name']),
                'personId' => (int) $row['contributor_id'],
                'role' => (string) ($row['credit_role_name'] ?? ''),
                'roleId' => (int) $row['credit_role_id'],
                'character' => (string) ($row['character_name'] ?? ''),
                'position' => $row['position'] === null ? null : (int) $row['position'],
            ];
        }

        return $credits;
    }

    // =======================================================================
    // WHAT IS INSIDE A GALLERY OR A COLLECTION
    // =======================================================================

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function createMember(array $body): array
    {
        $group = $this->group($this->intOrNull($body['group'] ?? null));
        $takesImages = $group instanceof Gallery;

        if ($takesImages) {
            $member = $this->em()->find(Image::class, $this->intOrNull($body['member'] ?? null) ?? 0);
            if (!$member instanceof Image) {
                throw new InvalidArgumentException(
                    'That picture is no longer in the library. A gallery holds pictures, so '
                    . 'upload it first and then add it here.'
                );
            }
        } else {
            $member = $this->em()->find(CoreEntity::class, $this->intOrNull($body['member'] ?? null) ?? 0);
            if (!$member instanceof CoreEntity) {
                throw new InvalidArgumentException('That is no longer in the catalogue.');
            }
            if ((int) $member->getId() === (int) $group->getId()) {
                throw new InvalidArgumentException('A collection cannot contain itself.');
            }
        }

        foreach ($this->catalogue()->membersFor((int) $group->getId()) as $row) {
            $already = $takesImages ? (int) $row['image_id'] : (int) $row['entity_id'];
            if ($already === (int) $member->getId()) {
                throw new InvalidArgumentException(
                    'That is already in here. Two membership rows for one thing would show it '
                    . 'twice on the page.'
                );
            }
        }

        $membership = new Membership(
            $this->pids()->generate('membership'),
            $group,
            $member
        );
        $membership->setPosition(
            $this->intOrNull($body['position'] ?? null)
            ?? $this->catalogue()->nextMemberPosition((int) $group->getId())
        );
        $this->em()->persist($membership);

        $report = $this->save([(int) $group->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'members' => $this->memberList((int) $group->getId()),
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function deleteMember(array $body): array
    {
        $membership = $this->em()->find(
            Membership::class,
            $this->intOrNull($body['membership'] ?? null) ?? 0
        );
        if (!$membership instanceof Membership) {
            throw new InvalidArgumentException('That has already been taken out.');
        }

        $groupId = (int) $membership->getGroup()->getId();
        $this->em()->remove($membership);
        $report = $this->save([$groupId]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'members' => $this->memberList($groupId),
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function reorderMembers(array $body): array
    {
        $group = $this->group($this->intOrNull($body['group'] ?? null));
        $order = $body['order'] ?? [];
        if (!is_array($order) || $order === []) {
            throw new InvalidArgumentException('Nothing was reordered: no order was sent.');
        }

        $known = [];
        foreach ($this->catalogue()->membersFor((int) $group->getId()) as $row) {
            $known[(int) $row['id']] = true;
        }

        $position = 1;
        $moved = 0;
        foreach ($order as $one) {
            $id = $this->intOrNull($one);
            if ($id === null || !isset($known[$id])) {
                throw new InvalidArgumentException(
                    'One of those is not in here any more. Reload and try again.'
                );
            }
            $membership = $this->em()->find(Membership::class, $id);
            // Unlike a core entity's `position`, `Membership::setPosition()`
            // exists for every member - there is no Group/Programme split to
            // work around here, so `reordered` is always the whole list.
            if ($membership instanceof Membership) {
                $membership->setPosition($position);
                $moved++;
            }
            $position++;
        }

        $report = $this->save([(int) $group->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'reordered' => $moved,
            'members' => $this->memberList((int) $group->getId()),
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @return array[]
     */
    private function memberList(int $groupId): array
    {
        $members = [];
        foreach ($this->catalogue()->membersFor($groupId) as $row) {
            $isPicture = (string) $row['kind'] === 'picture';
            $members[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'kind' => (string) $row['kind'],
                'title' => (string) ($isPicture ? $row['image_title'] : $row['entity_title']),
                'memberId' => (int) ($isPicture ? $row['image_id'] : $row['entity_id']),
                'typeLabel' => $isPicture
                    ? 'Picture'
                    : (CatalogueQueries::ENTITY_TYPES[(string) $row['entity_type']] ?? ''),
                'thumbnail' => $isPicture
                    ? $this->thumbnail((string) $row['image_pid'], (string) ($row['image_extension'] ?? ''))
                    : '',
                'editUrl' => $isPicture ? '' : $this->editUrlFor((string) $row['entity_pid']),
                'position' => $row['position'] === null ? null : (int) $row['position'],
            ];
        }

        return $members;
    }

    /** The group a membership write is about, refused if it is not one. */
    private function group(?int $id): Group
    {
        $group = $id === null ? null : $this->em()->find(CoreEntity::class, $id);
        if (!$group instanceof Group) {
            throw new InvalidArgumentException(
                'Only a gallery or a collection has members. A brand\'s episodes are its '
                . 'children, which is a different thing and a different panel.'
            );
        }

        return $group;
    }

    // =======================================================================
    // RE-PARENTING
    // =======================================================================

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function moveProgramme(array $body): array
    {
        $entity = $this->coreEntity($this->intOrNull($body['programme'] ?? null), 'programme');
        $type = $this->typeOf($entity);
        $formerParent = $entity->getParent();
        $formerParentId = $formerParent instanceof CoreEntity ? (int) $formerParent->getId() : 0;

        $parentId = $this->intOrNull($body['parent'] ?? null);
        $parent = null;

        if ($parentId !== null) {
            $parent = $this->coreEntity($parentId, 'programme');

            if ((int) $parent->getId() === (int) $entity->getId()) {
                throw new InvalidArgumentException(
                    'A programme cannot be inside itself. Choose something else, or take it out '
                    . 'of the tree altogether.'
                );
            }

            // THE CYCLE, checked at the write and not only at the search.
            // `ancestry` is the materialised path, so "is the proposed parent
            // beneath me" is a prefix test and not a walk.
            $row = $this->catalogue()->coreEntity((int) $entity->getId());
            $ancestry = (string) ($row['ancestry'] ?? '');
            $parentRow = $this->catalogue()->coreEntity((int) $parent->getId());
            $parentAncestry = (string) ($parentRow['ancestry'] ?? '');
            if ($ancestry !== '' && strpos($parentAncestry, $ancestry) === 0) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is inside "%s", so it cannot also be what contains it.',
                    (string) $parent->getTitle(),
                    (string) $entity->getTitle()
                ));
            }

            // THE EDITORIAL TREE, the inverse of the map the add menu is
            // built from - so "a brand can hold a series" is stated once.
            $allowed = $this->childTypesFor($this->typeOf($parent));
            if (!isset($allowed[$type])) {
                throw new InvalidArgumentException(sprintf(
                    '%s cannot contain %s.',
                    $this->article(CatalogueQueries::ENTITY_TYPES[$this->typeOf($parent)] ?? 'programme', true),
                    $this->article(CatalogueQueries::ENTITY_TYPES[$type] ?? $type, false)
                ));
            }
        }

        if ($formerParentId === ($parent instanceof CoreEntity ? (int) $parent->getId() : 0)) {
            return [
                'ok' => true,
                'moved' => false,
                'where' => $this->breadcrumbs($this->catalogue()->coreEntity((int) $entity->getId()) ?? []),
                'reload' => false,
            ];
        }

        // One assignment. The materialised-path listener reads the parent, and
        // Denormaliser recomputes ancestry, tleo_id and every aggregate count
        // on BOTH sides afterwards - which is why all three ids go to save().
        $entity->setParent($parent);
        $report = $this->save(array_filter([
            $formerParentId,
            $parent instanceof CoreEntity ? (int) $parent->getId() : 0,
            (int) $entity->getId(),
        ]));
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'moved' => true,
            'where' => $this->breadcrumbs($this->catalogue()->coreEntity((int) $entity->getId()) ?? []),
            // The whole page changes: the masthead branding, the context
            // links, the navigation strip and the episode list it is now in
            // are all drawn from the ancestry this just rewrote.
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    // =======================================================================
    // FEATURED ITEMS
    // =======================================================================

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function createPromotion(array $body): array
    {
        $context = $this->coreEntity($this->intOrNull($body['context'] ?? null), 'page');
        [$targetEntity, $targetImage] = $this->promotionTarget($body);

        $title = $this->plain((string) ($body['title'] ?? ''), 255);
        if ($title === '' && $targetEntity !== null) {
            // A featured item pointing at a programme can borrow its title,
            // which is what makes "add one, pick where it goes, done" a
            // complete action rather than a form with a required field in it.
            $title = $this->plain((string) $targetEntity->getTitle(), 255);
        }
        if ($title === '') {
            throw new InvalidArgumentException(
                'Give it a headline. A picture has no title of its own for the card to show.'
            );
        }

        // Past the end, so adding one never reshuffles what is there.
        $weighting = $this->nextWeighting((int) $context->getId());

        $promotion = new Promotion(
            $this->pids()->generate('promotion'),
            $targetEntity ?? $targetImage,
            new DateTime(),
            // Both dates are NOT NULL. Ten years is this schema's way of
            // saying indefinitely, and is what the form screen uses too.
            new DateTime('+10 years'),
            $weighting
        );
        $promotion->setContext($context);
        $promotion->setTitle($title);
        $promotion->setUri($this->plain((string) ($body['uri'] ?? ''), 255));
        $promotion->setShortSynopsis($this->plain((string) ($body['shortSynopsis'] ?? ''), 255));
        $promotion->setMediumSynopsis('');
        $promotion->setLongSynopsis('');
        $promotion->setIsActive(true);
        $promotion->setCascadesToDescendants(!empty($body['cascades']));

        $this->em()->persist($promotion);

        // The ONE flush, then the denormalisation refresh, on the CONTEXT:
        // `promotions_count` is what decides whether the panel renders.
        $report = $this->save([(int) $context->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'promotion' => $this->promotionCard($this->promotionRow((int) $promotion->getId())),
            // The page has to come back: the card is rendered by the real
            // public template with the option set that template chooses
            // (h_tag, image sizes, branding), and re-rendering it here would
            // mean copying those options into a second place. That copy IS
            // the second-renderer bug this whole editor exists to remove, so
            // the page is re-fetched instead and the card the author ends up
            // looking at is literally the visitor's card.
            'reload' => true,
            'focus' => 'promotion:' . $promotion->getPid(),
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function updatePromotion(array $body): array
    {
        $promotion = $this->findPromotion((string) ($body['promotion'] ?? ''));
        $row = $this->promotionRow((int) $promotion->getId());
        $formerContext = (int) ($row['context_id'] ?? 0);
        $reload = false;

        if (array_key_exists('title', $body)) {
            $title = $this->plain((string) $body['title'], 255);
            if ($title === '') {
                throw new InvalidArgumentException('It needs a headline.');
            }
            $promotion->setTitle($title);
        }

        if (array_key_exists('shortSynopsis', $body)) {
            $promotion->setShortSynopsis($this->plain((string) $body['shortSynopsis'], 255));
        }

        if (array_key_exists('uri', $body)) {
            $promotion->setUri($this->plain((string) $body['uri'], 255));
            $reload = true;
        }

        // The target, and the picture, are the same field in the schema:
        // `promotion_of_core_entity_id` and `promotion_of_image_id`, exactly
        // one of which is set. Changing either changes the card's image and
        // its link, so the page comes back.
        if (array_key_exists('target', $body) || array_key_exists('picture', $body)) {
            [$targetEntity, $targetImage] = $this->promotionTarget($body);
            $promotion->setPromotionOf($targetEntity ?? $targetImage);
            $reload = true;
        }

        if (array_key_exists('isActive', $body)) {
            $promotion->setIsActive((bool) $body['isActive']);
            $reload = true;
        }

        if (array_key_exists('cascades', $body)) {
            $promotion->setCascadesToDescendants((bool) $body['cascades']);
            $reload = true;
        }

        if (array_key_exists('weighting', $body)) {
            $weighting = $this->intOrNull($body['weighting']);
            if ($weighting === null || $weighting < 0 || $weighting > 10000) {
                throw new InvalidArgumentException('A weighting is a whole number from 0 to 10000.');
            }
            $promotion->setWeighting($weighting);
            $reload = true;
        }

        $report = $this->save(array_values(array_filter([$formerContext])));
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'promotion' => $this->promotionCard($this->promotionRow((int) $promotion->getId())),
            'reload' => $reload,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function deletePromotion(array $body): array
    {
        $promotion = $this->findPromotion((string) ($body['promotion'] ?? ''));
        $row = $this->promotionRow((int) $promotion->getId());

        // Read the context BEFORE the remove: afterwards the row is gone and
        // it is the former context whose `promotions_count` has to come down.
        $contextId = (int) ($row['context_id'] ?? 0);
        $title = (string) $promotion->getTitle();

        $this->em()->remove($promotion);
        $report = $this->save(array_values(array_filter([$contextId])));
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'removed' => $title,
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * Rewrite the weightings of one context's featured items to match the
     * order they were given in.
     *
     * ASCENDING, in steps of ten, from ten. Steps rather than 1,2,3 so that
     * somebody using the form screen afterwards has room to put one between
     * two others without renumbering; ascending because that is the direction
     * the read query sorts.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function reorderPromotions(array $body): array
    {
        $context = $this->coreEntity($this->intOrNull($body['context'] ?? null), 'page');
        $order = $body['order'] ?? [];
        if (!is_array($order) || $order === []) {
            throw new InvalidArgumentException('Nothing was reordered: no order was sent.');
        }

        $known = [];
        foreach ($this->catalogue()->promotionsFor((int) $context->getId()) as $row) {
            $known[(string) $row['pid']] = (int) $row['id'];
        }

        $weighting = 10;
        $moved = 0;
        foreach ($order as $pid) {
            $pid = is_scalar($pid) ? (string) $pid : '';
            if (!isset($known[$pid])) {
                // Silently skipping would reorder the rest and lose one card
                // somewhere the author cannot see. Say so instead.
                throw new InvalidArgumentException(
                    'One of those featured items is not on this page any more. Reload and try again.'
                );
            }
            /** @var Promotion|null $promotion */
            $promotion = $this->em()->find(Promotion::class, $known[$pid]);
            if ($promotion instanceof Promotion) {
                $promotion->setWeighting($weighting);
                $moved++;
            }
            $weighting += 10;
        }

        $report = $this->save([(int) $context->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'reordered' => $moved,
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * What a featured item points at: a core entity OR an image, and exactly
     * one of the two.
     *
     * @param array<string, mixed> $body
     * @return array{0: CoreEntity|null, 1: Image|null}
     */
    private function promotionTarget(array $body): array
    {
        $targetId = $this->intOrNull($body['target'] ?? null);
        $pictureId = $this->intOrNull($body['picture'] ?? null);

        if ($targetId !== null && $pictureId !== null) {
            throw new InvalidArgumentException(
                'A featured item points at one thing. Choose a programme or a picture, not both.'
            );
        }

        if ($targetId !== null) {
            /** @var CoreEntity|null $target */
            $target = $this->em()->find(CoreEntity::class, $targetId);
            if (!$target instanceof CoreEntity) {
                throw new InvalidArgumentException('That programme is no longer in the catalogue.');
            }

            return [$target, null];
        }

        if ($pictureId !== null) {
            /** @var Image|null $picture */
            $picture = $this->em()->find(Image::class, $pictureId);
            if (!$picture instanceof Image) {
                throw new InvalidArgumentException('That picture is no longer here.');
            }

            return [null, $picture];
        }

        throw new InvalidArgumentException(
            'Choose where it goes - a programme on this site, or a picture with a link of its own.'
        );
    }

    private function findPromotion(string $reference): Promotion
    {
        $reference = trim($reference);
        // `promotion:<pid>` is what the page's markup carries, because that
        // is what the domain object exposes; a bare pid or a row id are both
        // accepted so the inspector does not have to care which it has.
        if (strpos($reference, 'promotion:') === 0) {
            $reference = substr($reference, strlen('promotion:'));
        }

        $promotion = preg_match('/^\d+$/', $reference) === 1
            ? $this->em()->find(Promotion::class, (int) $reference)
            : $this->em()->getRepository(Promotion::class)->findOneBy(['pid' => $reference]);

        if (!$promotion instanceof Promotion) {
            throw new InvalidArgumentException('That featured item is no longer here.');
        }

        return $promotion;
    }

    /** One past the highest weighting already in this context. */
    private function nextWeighting(int $contextId): int
    {
        $rows = $this->catalogue()->promotionsFor($contextId);
        $highest = 0;
        foreach ($rows as $row) {
            $highest = max($highest, (int) $row['weighting']);
        }

        return min($highest + 10, 10000);
    }

    /** @return array<string, mixed> */
    private function promotionRow(int $id): array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT p.*, t.pid AS target_pid, t.title AS target_title, t.type AS target_type,'
            . ' i.pid AS image_pid, i.title AS image_title'
            . ' FROM promotion p'
            . ' LEFT JOIN core_entity t ON t.id = p.promotion_of_core_entity_id'
            . ' LEFT JOIN image i ON i.id = p.promotion_of_image_id'
            . ' WHERE p.id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : [];
    }

    /**
     * One featured item, as the inspector shows it.
     *
     * The SAME member names the article `Promotions` content block's
     * inspector uses, deliberately: section 5 says the two are separate code
     * paths that must look identical to the author, and "identical" starts
     * with the fields being called the same thing in both panels.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function promotionCard(array $row): array
    {
        if ($row === []) {
            return [];
        }

        return [
            'pid' => (string) ($row['pid'] ?? ''),
            'subject' => 'promotion:' . (string) ($row['pid'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'shortSynopsis' => (string) ($row['short_synopsis'] ?? ''),
            'uri' => (string) ($row['uri'] ?? ''),
            'weighting' => (int) ($row['weighting'] ?? 0),
            'isActive' => (bool) ($row['is_active'] ?? false),
            'cascades' => (bool) ($row['cascades_to_descendants'] ?? false),
            'target' => $this->intOrNull($row['promotion_of_core_entity_id'] ?? null),
            'targetPid' => (string) ($row['target_pid'] ?? ''),
            'targetTitle' => (string) ($row['target_title'] ?? ''),
            'targetType' => CatalogueQueries::ENTITY_TYPES[(string) ($row['target_type'] ?? '')]
                ?? (string) ($row['target_type'] ?? ''),
            'picture' => $this->intOrNull($row['promotion_of_image_id'] ?? null),
            'picturePid' => (string) ($row['image_pid'] ?? ''),
            'pictureTitle' => (string) ($row['image_title'] ?? ''),
            // Extension-aware; see App\Admin\Media\PictureThumbnail. A PNG
            // chosen here used to show as a placeholder in the panel while
            // rendering correctly on the card.
            'pictureThumbnail' => $this->thumbnail((string) ($row['image_pid'] ?? '')),
        ];
    }

    /**
     * One picture, named and shown, for a panel that offers to change it.
     *
     * Nobody recognises a picture by its reference, which is the whole
     * argument behind the picker: the title and a thumbnail, and the
     * thumbnail is extension-aware (App\Admin\Media\PictureThumbnail) because
     * a PNG used to show as a placeholder in a panel while rendering
     * correctly on the page.
     *
     * @return array<string, mixed>|null
     */
    private function pictureCard(?int $imageId): ?array
    {
        if ($imageId === null) {
            return null;
        }

        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT id, pid, title FROM image WHERE id = :id',
            ['id' => $imageId]
        );

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'pid' => (string) $row['pid'],
            'title' => (string) $row['title'],
            'thumbnail' => $this->thumbnail((string) $row['pid']),
        ];
    }

    // =======================================================================
    // CHILDREN: episodes, series, clips
    // =======================================================================

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function createChild(array $body): array
    {
        $parent = $this->coreEntity($this->intOrNull($body['parent'] ?? null), 'programme');
        $type = (string) ($body['type'] ?? 'episode');

        $allowed = $this->childTypesFor((string) $this->typeOf($parent));
        if (!isset($allowed[$type])) {
            throw new InvalidArgumentException(sprintf(
                '%s cannot contain %s.',
                $this->article(CatalogueQueries::ENTITY_TYPES[(string) $this->typeOf($parent)] ?? 'programme', true),
                $this->article(CatalogueQueries::ENTITY_TYPES[$type] ?? $type, false)
            ));
        }

        $title = $this->plain((string) ($body['title'] ?? ''), 255);
        if ($title === '') {
            throw new InvalidArgumentException('Give it a title. Everything else can wait.');
        }

        $position = $this->intOrNull($body['position'] ?? null) ?? $this->nextPosition((int) $parent->getId());

        $child = $this->newEntityOfType($type, $title);
        $child->setParent($parent);
        $child->setPosition($position);
        // Inherited rather than asked for: an episode of a radio brand is on
        // the radio, and making somebody answer that per episode is the kind
        // of question a publishing system should be able to work out.
        $child->setMasterBrand($parent->getMasterBrand());

        // A picture uploaded in the same panel (api.addPicture first, then
        // this with its pid). One that is not in the library is refused
        // rather than quietly dropped.
        $picturePid = trim((string) ($body['picture'] ?? ''));
        if ($picturePid !== '') {
            $picture = $this->em()->getRepository(Image::class)->findOneBy(['pid' => $picturePid]);
            if (!$picture instanceof Image) {
                throw new InvalidArgumentException('That picture is not in the library any more.');
            }
            $child->setImage($picture);
        }

        // project_space cascades from the parent and both Show controllers
        // 404 a page whose space differs from its parent's. Inheriting it
        // here is why a newly added episode has a page at all.
        $this->em()->persist($child);

        // ONE flush, no version in it. See the method docblock: a Version in
        // the same flush as its programme item can be ordered first by
        // Doctrine and `version.programme_item_id` is NOT NULL.
        $report = $this->save([(int) $parent->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'child' => $this->treeNode($this->catalogue()->coreEntity((int) $child->getId()) ?? []),
            // Where to go to give it a version, a broadcast and a file. Said
            // rather than done, because an author adding twelve episodes
            // wants to stay here.
            // "All settings" for the thing just created: the FORM, not
            // `admin_programme_edit`, which opens the editing surface.
            'advancedUrl' => $this->generateUrl('admin_programme_settings', ['id' => (int) $child->getId()]),
            'versionsUrl' => in_array($type, CatalogueQueries::ITEM_TYPES, true)
                ? $this->generateUrl('admin_versions', ['id' => (int) $child->getId()])
                : null,
            'editUrl' => $this->editUrlFor((string) $child->getPid()),
            // Rapid entry: what the next one will be called position-wise, so
            // the client can say so and the author never types a number.
            'nextPosition' => $position + 1,
            'reload' => (bool) ($body['reload'] ?? false),
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /**
     * Rewrite the `position` of a parent's children to the order given.
     *
     * Position, not a stored layout. A programme's episode list is DERIVED
     * from its children (section 8), and `position` is the real field behind
     * dragging one up - which is why the UI says so rather than implying the
     * author is arranging a list.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function reorderChildren(array $body): array
    {
        $parent = $this->coreEntity($this->intOrNull($body['parent'] ?? null), 'programme');
        $order = $body['order'] ?? [];
        if (!is_array($order) || $order === []) {
            throw new InvalidArgumentException('Nothing was reordered: no order was sent.');
        }

        $known = [];
        foreach ($this->catalogue()->childrenFor((int) $parent->getId()) as $row) {
            $known[(string) $row['pid']] = (int) $row['id'];
        }

        $position = 1;
        $moved = 0;
        foreach ($order as $pid) {
            $pid = is_scalar($pid) ? (string) $pid : '';
            if (!isset($known[$pid])) {
                throw new InvalidArgumentException(
                    'One of those is not inside this programme any more. Reload and try again.'
                );
            }
            $child = $this->em()->find(CoreEntity::class, $known[$pid]);
            // `setPosition()` is on Programme, NOT on CoreEntity, even though
            // `position` is a column on `core_entity`: a Group - a gallery or
            // a collection - has no setter for it in the pinned vendor
            // package. So a gallery sitting among a brand's children is
            // skipped rather than written to, and `reordered` in the answer
            // counts what actually moved so the UI cannot claim otherwise.
            if ($child instanceof Programme) {
                $child->setPosition($position);
                $moved++;
            }
            $position++;
        }

        $report = $this->save([(int) $parent->getId()]);
        $this->forgetCachedProgrammes();

        return [
            'ok' => true,
            'reordered' => $moved,
            'reload' => true,
            'denormalised' => $report->isNoOp() ? [] : $report->getSteps(),
        ];
    }

    /** One past the highest position among a parent's children. */
    private function nextPosition(int $parentId): int
    {
        $highest = (int) $this->em()->getConnection()->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM core_entity WHERE parent_id = :parent',
            ['parent' => $parentId]
        );

        return $highest + 1;
    }

    private function newEntityOfType(string $type, string $title): Programme
    {
        // `core_entity`, not the type: a brand, a series, an episode and a
        // clip are one TABLE with a discriminator, and PidGenerator's
        // argument is the table whose pids have to stay unique. Passing the
        // type is refused by its allow-list, which is the allow-list doing
        // its job.
        $pid = $this->pids()->generate('core_entity');

        switch ($type) {
            case 'series':
                return new Series($pid, $title);
            case 'clip':
                return new Clip($pid, $title);
            case 'episode':
            default:
                return new Episode($pid, $title);
        }
    }

    /**
     * Which child types it makes sense to add to a parent of `$type`.
     *
     * Not the schema's answer - the schema would allow almost anything under
     * almost anything - but the EDITORIAL answer, which is narrower and is
     * what stops the add menu being a list of eight words most of which are
     * wrong here.
     *
     * @return array<string, string>
     */
    private function childTypesFor(string $type): array
    {
        switch ($type) {
            case 'brand':
                return ['series' => 'Series', 'episode' => 'Episode', 'clip' => 'Clip'];
            case 'series':
                return ['episode' => 'Episode', 'clip' => 'Clip'];
            case 'collection':
            case 'season':
            case 'franchise':
                return ['episode' => 'Episode', 'clip' => 'Clip'];
            default:
                // An episode, a clip and a gallery contain nothing. A clip of
                // an episode is a clip of the BRAND in this schema, which is
                // why offering "add a clip" here would create it in the wrong
                // place.
                return [];
        }
    }

    /**
     * "an episode", "a series" - because "A episode cannot contain a
     * episode" is a sentence that makes a publishing system look unfinished,
     * and every one of these messages is shown to a person.
     */
    private function article(string $noun, bool $capital): string
    {
        $noun = strtolower($noun);
        $article = strpos('aeiou', $noun[0] ?? 'x') !== false ? 'an' : 'a';

        return ($capital ? ucfirst($article) : $article) . ' ' . $noun;
    }

    private function typeOf(CoreEntity $entity): string
    {
        $parts = explode('\\', get_class($entity));

        return strtolower((string) end($parts));
    }

    // =======================================================================

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @return array<string, mixed>
     */
    private function entityAnswer(array $answer): array
    {
        $results = [];
        foreach ($answer['rows'] as $row) {
            $results[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'type' => (string) $row['type'],
                'typeLabel' => (string) ($row['typeLabel'] ?? ''),
                'title' => (string) $row['title'],
                // "Bramble Hill > Series 2" - without it two series called
                // "Series 2" are indistinguishable, which is the whole reason
                // this is not a list of titles.
                'path' => (string) ($row['path'] ?? ''),
                'embargoed' => (bool) ($row['is_embargoed'] ?? false),
                'editUrl' => $this->editUrlFor((string) $row['pid']),
            ];
        }

        return $this->capped($answer, $results);
    }

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @return array<string, mixed>
     */
    private function pictureAnswer(array $answer): array
    {
        $results = [];
        foreach ($answer['rows'] as $row) {
            $results[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'title' => (string) $row['title'],
                'path' => '',
                // The extension the row actually has, not an assumed `.jpg`.
                // See App\Admin\Media\PictureThumbnail for why that mattered.
                'thumbnail' => $this->thumbnail((string) $row['pid'], (string) ($row['extension'] ?? '')),
            ];
        }

        return $this->capped($answer, $results);
    }

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @return array<string, mixed>
     */
    private function personAnswer(array $answer): array
    {
        $results = [];
        foreach ($answer['rows'] as $row) {
            $results[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'title' => (string) ($row['presentation_name'] ?: $row['name']),
                'path' => (string) ($row['presentation_name'] ? $row['name'] : ''),
            ];
        }

        return $this->capped($answer, $results);
    }

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @return array<string, mixed>
     */
    private function serviceAnswer(array $answer): array
    {
        $results = [];
        foreach ($answer['rows'] as $row) {
            $results[] = [
                'id' => (int) $row['id'],
                'pid' => (string) ($row['sid'] ?? ''),
                'title' => (string) $row['name'],
                // The network, unless it is the same words as the service -
                // which it often is, and "Coastline Radio | Coastline Radio"
                // reads like a rendering fault rather than a hierarchy.
                'path' => (string) ($row['network_name'] ?? '') === (string) $row['name']
                    ? ''
                    : (string) ($row['network_name'] ?? ''),
            ];
        }

        return $this->capped($answer, $results);
    }

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @return array<string, mixed>
     */
    private function versionAnswer(array $answer): array
    {
        $results = [];
        foreach ($answer['rows'] as $row) {
            $duration = (int) ($row['duration'] ?? 0);
            $results[] = [
                'id' => (int) $row['id'],
                'pid' => (string) $row['pid'],
                'title' => (string) $row['item_title'],
                'path' => trim(
                    (string) ($row['path'] ?? '')
                    . ($duration > 0 ? sprintf(' - %d:%02d', intdiv($duration, 60), $duration % 60) : '')
                ),
            ];
        }

        return $this->capped($answer, $results);
    }

    /**
     * @param array $answer a searchXxx() answer: rows, total, limit, capped
     * @param array[] $results
     * @return array<string, mixed>
     */
    private function capped(array $answer, array $results): array
    {
        return [
            'results' => $results,
            'total' => $answer['total'],
            'shown' => count($results),
            'capped' => $answer['capped'],
            // Said in words HERE rather than assembled in JavaScript, because
            // it is the sentence that stops somebody concluding the thing
            // they want is not in the catalogue.
            'note' => $answer['capped']
                ? sprintf(
                    'Showing %d of %d. Type more to narrow it down.',
                    count($results),
                    $answer['total']
                )
                : '',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function treeNode(array $row): array
    {
        if ($row === []) {
            return [];
        }

        $type = (string) ($row['type'] ?? '');

        return [
            'id' => (int) ($row['id'] ?? 0),
            'pid' => (string) ($row['pid'] ?? ''),
            'type' => $type,
            'typeLabel' => CatalogueQueries::ENTITY_TYPES[$type] ?? $type,
            'title' => (string) ($row['title'] ?? ''),
            'path' => (string) ($row['path'] ?? ''),
            'position' => $this->intOrNull($row['position'] ?? null),
            'children' => (int) ($row['child_count'] ?? 0),
            'promotions' => (int) ($row['promotions_count'] ?? 0),
            'embargoed' => (bool) ($row['is_embargoed'] ?? false),
            'editUrl' => $this->editUrlFor((string) ($row['pid'] ?? '')),
            'accepts' => $this->childTypesFor($type),
        ];
    }

    /**
     * @param array<string, mixed> $row a core_entity row
     * @return array[]
     */
    private function breadcrumbs(array $row): array
    {
        $ids = [];
        foreach (explode(',', (string) ($row['ancestry'] ?? '')) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int) $part;
            }
        }
        array_pop($ids);

        if ($ids === []) {
            return [];
        }

        $found = $this->em()->getConnection()->fetchAll(
            'SELECT id, pid, title, type FROM core_entity WHERE id IN (?)',
            [$ids],
            [\Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
        );

        $byId = [];
        foreach ($found as $one) {
            $byId[(int) $one['id']] = $one;
        }

        $crumbs = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $crumbs[] = [
                'id' => $id,
                'pid' => (string) $byId[$id]['pid'],
                'title' => (string) $byId[$id]['title'],
                'editUrl' => $this->editUrlFor((string) $byId[$id]['pid']),
            ];
        }

        return $crumbs;
    }

    /**
     * The EDITING address of a programme page.
     *
     * Generated by the router from the real public route and then prefixed,
     * never built by string concatenation in JavaScript - the routes stay in
     * config/routes/*.yaml and there is one idea of what a programme's
     * address is.
     */
    private function editUrlFor(string $pid): string
    {
        if ($pid === '') {
            return '';
        }

        $base = rtrim($this->generateUrl('admin_wysiwyg', ['path' => '']), '/');

        return $base . $this->generateUrl('find_by_pid', ['pid' => $pid]);
    }

    private function coreEntity(?int $id, string $calledWhat): CoreEntity
    {
        $entity = $id === null ? null : $this->em()->find(CoreEntity::class, $id);
        if (!$entity instanceof CoreEntity) {
            throw new InvalidArgumentException(sprintf(
                'The %s this belongs to is no longer in the catalogue. Reload and try again.',
                $calledWhat
            ));
        }

        return $entity;
    }

    private function forgetCachedProgrammes(): void
    {
        $this->get(ProgrammeCacheReset::class)->clear();
    }

    /** @return int[] */
    private function idList(string $raw): array
    {
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int) $part;
            }
        }

        return array_slice($ids, 0, 10);
    }
}
