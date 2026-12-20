<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Catalogue\PodcastQuickAdd;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Admin\Pid\PidGenerator;
use App\Admin\Wysiwyg\SurfaceRegistry;
use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Brand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Collection;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Gallery;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\MasterBrand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Podcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Programme;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Season;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Series;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\ValueObject\PartialDate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The programme spine: brands, series, episodes, clips, galleries and
 * collections.
 *
 * ONE controller for all six, because in the database they are one table -
 * `core_entity`, single-table inheritance on a `type` discriminator - and in
 * the editorial model they are one idea with different shapes. Six near-
 * identical controllers would be six places to forget the denormalisation
 * refresh. The form varies by type (only a container has an expected child
 * count or a podcast; only an item has a media type and a release date) and
 * everything else is shared.
 *
 * ================================ PIDS =====================================
 *
 * Generated, never typed. A pid has to be at least eight lower-case
 * alphanumerics with NO VOWELS, because that is what the routes match; a pid
 * with a vowel in it inserts happily and then 404s on every page about it.
 * See App\Admin\Pid\PidGenerator.
 *
 * ========================= THE FLUSH-ORDERING TRAP =========================
 *
 * A programme item is created and flushed BEFORE anything that references it.
 * `version.programme_item_id` is NOT NULL, and interleaving creates and
 * flushes lets Doctrine order a Version's INSERT before its ProgrammeItem's.
 * That is why creating an episode here saves the episode and then redirects to
 * the versions screen, rather than offering both on one form: the ordering is
 * enforced by the shape of the UI and cannot be got wrong.
 *
 * ========================== AND THE REFRESH ================================
 *
 * Every save goes through AdminController::save(), which flushes and then runs
 * the denormalisation refresh for the entity and everything whose counters
 * depend on it. Creating an episode under a series moves the series', the
 * brand's and the tleo's counts; without that, /programmes orders the new
 * programme last and the programme nav offers no Episodes section.
 */
class ProgrammeController extends AdminController
{
    /**
     * The entity class for each discriminator value Admin can create.
     *
     * SEASON WAS ADDED when a season got a page. The rule here has always
     * been "Admin does not create a row nobody can look at", and the reason
     * `season` was absent was that it rendered the upstream "It Lives!"
     * placeholder. It renders templates/find_by_pid/group.html.twig now - the
     * same page as a collection, which is what both of them are - so the
     * reason is gone.
     *
     * FRANCHISE IS STILL ABSENT, and that one is not waiting for work:
     * App\EventSubscriber\FindByPidRouterSubscriber 404s a franchise pid on
     * purpose ("which v3 does not support"), so a franchise is a row with no
     * page at all. It is still listed by CatalogueQueries so an imported one
     * can be seen and edited.
     */
    private const CLASSES = [
        'brand' => Brand::class,
        'series' => Series::class,
        'episode' => Episode::class,
        'clip' => Clip::class,
        'gallery' => Gallery::class,
        'collection' => Collection::class,
        'season' => Season::class,
    ];

    /**
     * Capability sets, because the vendor class hierarchy is NOT the same
     * shape as the discriminator list and getting that wrong means a form
     * field that silently discards what was typed into it.
     *
     *   Brand, Series      ProgrammeContainer -> position, expected child
     *                      count, is_podcastable, has_supporting_content
     *   Episode, Clip      ProgrammeItem      -> position, media type,
     *                      duration, release date, has_supporting_content
     *   Collection         GroupProgrammeContainer -> is_podcastable ONLY. It
     *                      is a Group, not a Programme, so it has no
     *                      position; and no expected child count, which is on
     *                      ProgrammeContainer.
     *   Season             GroupProgrammeContainer, the same as Collection -
     *                      but NOT in PODCASTABLE. A podcastable thing is one
     *                      whose page is a feed of downloadable episodes
     *                      (App\Controller\Podcast\PodcastController takes a
     *                      brand, a series or a collection); nothing in this
     *                      application builds a feed from a season, so
     *                      offering the podcast fields would be offering a
     *                      setting with no effect.
     *   Gallery            Group              -> none of the above.
     */
    private const PROGRAMMES = ['brand', 'series', 'episode', 'clip'];
    private const CONTAINERS = ['brand', 'series'];
    private const ITEMS = ['episode', 'clip'];
    private const PODCASTABLE = ['brand', 'series', 'collection'];

    /** Which types may be a given type's parent. The editorial tree. */
    private const PARENTS = [
        'brand' => [],
        'series' => ['brand', 'series'],
        'episode' => ['brand', 'series'],
        'clip' => ['brand', 'series', 'episode'],
        'gallery' => ['brand', 'series', 'episode'],
        'collection' => ['brand', 'series', 'collection'],
        // A season may also sit at the top level, which is what leaving the
        // field blank does. Seasons that span programmes usually do.
        'season' => ['brand', 'series', 'season'],
    ];

    /**
     * FINDING A PROGRAMME: a drill-down, with search as the other way in.
     *
     * Two modes on one screen, and which one you are in is decided by the
     * query string alone:
     *
     *   BROWSE   no `q` and no `type`. One level of the tree - the top-level
     *            programmes, or the children of `inside`. Click a row to open
     *            its page; click "Inside" to go a level down; the breadcrumb
     *            comes back up. This is the default because it is the only
     *            mode that answers "what is in this catalogue".
     *   SEARCH   `q` or `type` given. The flat, paged list this screen used
     *            to be, across the WHOLE catalogue and not the level you were
     *            standing on - because drilling is useless when you already
     *            know what you want and it is three levels down, and a search
     *            scoped to the level you happen to be in would be a search
     *            that cannot find it.
     *
     * The list's job is to FIND a programme, not to edit one. Every row leads
     * to that programme's own editing surface (admin_programme_edit, which
     * opens the page), exactly as the editing surface's tree panel's nodes do.
     * There is one idea of what "open this programme" means and it is the
     * same one everywhere.
     *
     * `inside` rather than `parent`: principle 5. The author is standing
     * inside a brand looking at its series, and the word for that is not a
     * foreign key.
     */
    public function index(Request $request): Response
    {
        $type = (string) $request->query->get('type', '');
        $search = trim((string) $request->query->get('q', ''));
        $page = max(1, (int) $request->query->get('page', 1));
        $inside = max(0, (int) $request->query->get('inside', 0));

        $searching = $search !== '' || $type !== '';

        // The programme being looked inside, if any - and if it has gone,
        // browsing falls back to the top level rather than showing an empty
        // level belonging to nothing.
        $container = $inside ? $this->catalogue()->coreEntity($inside) : null;
        if ($container === null) {
            $inside = 0;
        }

        if ($searching) {
            $result = $this->catalogue()->coreEntities($type ?: null, $search, $page);
        } else {
            $result = $this->catalogue()->level($inside ?: null, $page);
        }

        return $this->renderAdmin('admin/programme/index.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => $container === null ? 'Programmes' : (string) $container['title'],
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'perPage' => CatalogueQueries::PER_PAGE,
            'type' => $type,
            'search' => $search,
            'searching' => $searching,
            'inside' => $inside,
            'container' => $container,
            // Outermost first, so the breadcrumb reads left to right. The
            // container itself is NOT in it - it is the heading.
            'trail' => $inside ? $this->catalogue()->ancestorsOf($inside) : [],
            // Which kinds may be created HERE. At the top level that is a
            // brand and nothing else; inside a series it is an episode, a
            // clip, a gallery. Same answer as the create form would give, so
            // the button cannot offer something the form then refuses.
            'addable' => $this->addableInside($container),
            'containerTypes' => CatalogueQueries::CONTAINER_TYPES,
            // A gallery's and a collection's contents are `membership` rows,
            // not children, so drilling into one by parent_id would show
            // nothing while its page lists twelve things. The template offers
            // "Contents" for these and "Inside" for everything else.
            'groupTypes' => ['gallery', 'collection', 'season', 'franchise'],
            'types' => CatalogueQueries::ENTITY_TYPES,
            'creatable' => array_intersect_key(CatalogueQueries::ENTITY_TYPES, self::CLASSES),
        ]);
    }

    /**
     * OPEN A PROGRAMME: go to its page, with editing turned on.
     *
     * `/admin/programmes/{id}` -> `/admin/edit/programmes/{pid}`.
     *
     * A redirect rather than a render, because the two addresses identify the
     * same thing by different keys: ADMIN SCREENS ARE KEYED BY ID AND EDITING
     * SURFACES BY PID, and resolving one to the other is this method's whole
     * job. Nothing that links here has to know a pid exists, which is why
     * every "go to this programme" link in Admin can be the same link.
     *
     * Three ways this falls back to the settings form, none of them a 404:
     *
     *   - the kind of programme has no editing surface yet (a clip, a
     *     collection, a season - see
     *     App\Admin\Wysiwyg\SurfaceRegistry::hasProgrammeSurface);
     *   - the pid is one the public routes cannot match, which an imported
     *     catalogue can contain and Admin is exactly the tool for;
     *   - the row has gone, which is the only case that goes back to the list.
     *
     * The editing surface itself will refuse a page it cannot edit, and does
     * so with a sentence. But being sent somewhere that refuses is a worse
     * answer than being sent to the screen that works, when Admin already
     * knows which is which before it generates the link.
     */
    public function open(int $id): Response
    {
        $row = $this->catalogue()->coreEntity($id);
        if ($row === null) {
            $this->problem('That programme no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $pid = (string) $row['pid'];
        $editable = SurfaceRegistry::hasProgrammeSurface((string) $row['type'])
            && preg_match(PidGenerator::PATTERN, $pid) === 1;

        if (!$editable) {
            return $this->redirectToRoute('admin_programme_settings', ['id' => $id]);
        }

        // Generated by the ROUTER from the real public route and then
        // prefixed, never assembled from string parts: there is one idea of
        // what a programme's public address is and it lives in
        // config/routes.yaml.
        $base = rtrim($this->generateUrl('admin_wysiwyg', ['path' => '']), '/');

        return $this->redirect($base . $this->generateUrl('find_by_pid', ['pid' => $pid]));
    }

    /**
     * Which kinds of programme can be created inside this one.
     *
     * The inverse of self::PARENTS, so the two cannot drift: a button that
     * offered an episode inside an episode would lead straight to a form that
     * refuses it. At the top level (`$container` null) the answer is whatever
     * may have no parent, which is a brand.
     *
     * @param array<string, mixed>|null $container
     * @return array<string, string> type => label
     */
    private function addableInside(?array $container): array
    {
        $inside = $container === null ? null : (string) $container['type'];

        $addable = [];
        foreach (array_keys(self::CLASSES) as $type) {
            $parents = self::PARENTS[$type] ?? [];
            $allowed = $inside === null ? $parents === [] : in_array($inside, $parents, true);
            if ($allowed) {
                $addable[$type] = CatalogueQueries::ENTITY_TYPES[$type] ?? $type;
            }
        }

        return $addable;
    }

    public function new(Request $request): Response
    {
        $type = (string) $request->query->get('type', $request->request->get('type', 'brand'));
        if (!isset(self::CLASSES[$type])) {
            $this->problem(sprintf('Admin cannot create a "%s".', $type));

            return $this->redirectToRoute('admin_programmes');
        }

        $parentId = (int) $request->query->get('parent', 0);
        $form = $this->buildForm($type, null, $parentId ?: null);

        if ($form->handle($request)) {
            $class = self::CLASSES[$type];
            /** @var CoreEntity $entity */
            $entity = new $class(
                $this->pids()->generate('core_entity'),
                $form->getString('title')
            );

            $this->apply($entity, $form, $type);
            $pictureProblem = $this->uploadedPicture($entity, $form);

            $this->em()->persist($entity);
            // Flush and refresh in one step, and before anything can reference
            // this row. See the flush-ordering note in the class docblock.
            $report = $this->save([$this->parentIdOf($form), (int) $entity->getId()]);

            $this->noticeWithDenormalisation(
                sprintf('Created %s "%s" (%s).', $type, $entity->getTitle(), $entity->getPid()),
                $report
            );
            if ($pictureProblem !== null) {
                $this->problem($pictureProblem . ' The ' . $type . ' was saved without it.');
            }

            if (in_array($type, self::ITEMS, true)) {
                // An episode or clip is not playable or schedulable until it
                // has a version, so go straight there.
                return $this->redirectToRoute('admin_versions', ['id' => $entity->getId()]);
            }

            // AND THEN YOU ARE LOOKING AT IT. `admin_programme_edit` opens
            // the new programme's own page with editing on, so a brand just
            // created is somewhere you can add an episode to rather than a
            // form you have to leave. It falls back to this form by itself
            // for the kinds that have no page yet.
            return $this->redirectToRoute('admin_programme_edit', ['id' => $entity->getId()]);
        }

        return $this->renderAdmin('admin/programme/form.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'New ' . $type,
            'form' => $form,
            'type' => $type,
            'entity' => null,
            'action' => $this->generateUrl('admin_programme_new', ['type' => $type]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        $row = $this->catalogue()->coreEntity($id);
        if ($row === null) {
            $this->problem('That programme no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        /** @var CoreEntity|null $entity */
        $entity = $this->em()->find(CoreEntity::class, $id);
        if ($entity === null) {
            $this->problem('That programme no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $type = (string) $row['type'];
        $form = $this->buildForm($type, $row, null);

        if ($form->handle($request)) {
            $formerParent = (int) ($row['parent_id'] ?? 0);
            $entity->setTitle($form->getString('title'));
            $this->apply($entity, $form, $type);
            $pictureProblem = $this->uploadedPicture($entity, $form);

            $report = $this->save(array_filter([$formerParent, $this->parentIdOf($form), $id]));

            $this->noticeWithDenormalisation(
                sprintf('Saved "%s".', $entity->getTitle()),
                $report
            );
            if ($pictureProblem !== null) {
                $this->problem($pictureProblem . ' Everything else was saved.');
            }

            // Back to the SETTINGS screen, not to the page: somebody who
            // has just set an embargo flag and a weighting is still working
            // in here.
            return $this->redirectToRoute('admin_programme_settings', ['id' => $id]);
        }

        return $this->renderAdmin('admin/programme/form.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => $row['title'],
            'form' => $form,
            'type' => $type,
            'entity' => $row,
            'versions' => in_array($type, self::ITEMS, true)
                ? $this->catalogue()->versionsOf($id)
                : [],
            'children' => $this->children($id),
            // Whether there is a page to go back to. A clip, a collection and
            // a season have no editing surface yet, and offering "Open the
            // page" on one would reload this very screen - the fallback in
            // open() is there to keep a link safe, not to make a button that
            // does nothing.
            'hasPage' => SurfaceRegistry::hasProgrammeSurface($type)
                && preg_match(PidGenerator::PATTERN, (string) $row['pid']) === 1,
            'action' => $this->generateUrl('admin_programme_settings', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * The "Upload a picture" field: a new Image made from the file, set as
     * the programme's picture (over whatever the Image select said). The
     * same path as Images > New, so the picture is in the library too.
     *
     * @return string|null why the file was refused; the programme saves anyway
     */
    private function uploadedPicture(CoreEntity $entity, Form $form): ?string
    {
        $file = $form->has('image_upload') ? $form->getFile('image_upload') : null;
        if ($file === null) {
            return null;
        }

        $image = new Image($this->pids()->generate('image'), mb_substr($entity->getTitle(), 0, 128));
        $image->setType('standard');
        $this->em()->persist($image);

        try {
            $this->media()->attachToImage($image, $file, ['flush' => false]);
        } catch (MediaException $e) {
            $this->em()->remove($image);

            return 'The picture was not used: ' . $e->getMessage();
        }

        $entity->setImage($image);

        return null;
    }

    private function imageAcceptAttribute(): string
    {
        $types = $this->media()->acceptedTypes(MediaKind::IMAGE);
        $extensions = array_map(function (string $extension): string {
            return '.' . $extension;
        }, array_keys($types));

        return implode(',', array_merge($extensions, array_values(array_unique($types))));
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_programme_settings', ['id' => $id]);
        }

        $row = $this->catalogue()->coreEntity($id);
        /** @var CoreEntity|null $entity */
        $entity = $this->em()->find(CoreEntity::class, $id);
        if ($row === null || $entity === null) {
            $this->problem('That programme no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $children = $this->children($id);
        if ($children) {
            // The FK is ON DELETE SET NULL, so deleting a brand would orphan
            // its series rather than fail - silently detaching a whole tree.
            // Refuse, and say what to do.
            $this->problem(sprintf(
                '"%s" still has %d child programme%s. Move or delete those first - '
                . 'deleting this would leave them with no parent rather than remove them.',
                $row['title'],
                count($children),
                count($children) === 1 ? '' : 's'
            ));

            return $this->redirectToRoute('admin_programme_settings', ['id' => $id]);
        }

        // ITS VERSIONS GO WITH IT, and they have to go FIRST.
        //
        // `version.programme_item_id` is the one foreign key into core_entity
        // that is ON DELETE RESTRICT - every other one cascades or nulls - so
        // deleting an episode that has ever had a file threw a foreign key
        // violation and the author got a 500 with nothing said. On this
        // product's headline journey that is EVERY episode: the podcast
        // quick-add makes a version and a media row for each one, so the one
        // entity a podcaster creates was the one entity they could not remove.
        //
        // The files go through MediaUploader::remove(), which is what the
        // version screen's own delete does and what keeps the two in step: it
        // clears the availability flags the version set and collects the bytes
        // from storage, neither of which the database cascade would do.
        $versions = $this->em()->getRepository(Version::class)->findBy(['programmeItem' => $id]);
        foreach ($versions as $version) {
            // Segments are the other RESTRICT, one level down. Nothing in this
            // admin creates one, so this is a guard against imported data
            // rather than a path anybody walks - and refusing with a sentence
            // is better than the violation.
            if ($this->segmentEventCount((int) $version->getId()) > 0) {
                $this->problem(sprintf(
                    '"%s" has a version with segments on it. Those have no screen here yet, '
                    . 'so this programme cannot be deleted from Admin.',
                    $row['title']
                ));

                return $this->redirectToRoute('admin_programme_settings', ['id' => $id]);
            }
        }

        $title = (string) $row['title'];
        $formerParent = (int) ($row['parent_id'] ?? 0);

        foreach ($versions as $version) {
            foreach ($this->em()->getRepository(Media::class)->findBy(['version' => $version->getId()]) as $media) {
                $this->media()->remove($media, false);
            }
            $this->em()->remove($version);
        }

        $this->em()->remove($entity);
        // The row is gone, so it is the FORMER PARENT whose counters have to
        // be recounted; passing the deleted id would find nothing.
        $report = $this->save(array_filter([$formerParent]));

        $this->noticeWithDenormalisation(sprintf('Deleted "%s".', $title), $report);

        return $this->redirectToRoute('admin_programmes');
    }

    // =======================================================================

    private function segmentEventCount(int $versionId): int
    {
        return (int) $this->em()->getConnection()->fetchColumn(
            'SELECT COUNT(*) FROM segment_event WHERE version_id = :id',
            ['id' => $versionId]
        );
    }

    /**
     * @param array<string, mixed>|null $row null for a create
     */
    private function buildForm(string $type, ?array $row, ?int $defaultParent): Form
    {
        $isProgramme = in_array($type, self::PROGRAMMES, true);
        $isContainer = in_array($type, self::CONTAINERS, true);
        $isItem = in_array($type, self::ITEMS, true);
        $isPodcastable = in_array($type, self::PODCASTABLE, true);
        $parentTypes = self::PARENTS[$type] ?? [];

        $fields = [];

        if ($row !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $row['pid'])
                ->section('Identity')
                ->help('Generated when this was created. It is in every public URL for this programme, so it never changes.')
                ->narrow();
            // "Podcast brand" when the flag below is on, because that is the
            // thing the author made and the difference they can see on the
            // site. The row is passed rather than the bare type so there is
            // one definition of the wording.
            $fields[] = Field::readOnly(
                'type',
                'Type',
                CatalogueQueries::typeLabel(['type' => $type] + $row)
            )->narrow();
        }

        $fields[] = Field::text('title', 'Title')
            ->required()
            ->maxLength(128)
            ->withValue($row['title'] ?? '')
            ->section($row === null ? 'Identity' : 'Identity')
            ->help('Shown wherever this is listed, and used for search.');

        if ($parentTypes) {
            $choices = $this->catalogue()->containerChoices(
                $parentTypes,
                $row !== null ? (int) $row['id'] : null
            );
            $fields[] = Field::select('parent', 'Parent', $choices)
                // SEARCHED, NOT SCROLLED. This is the field the complaint was
                // about. `containerChoices()` above has already excluded this
                // entity's own subtree from the options; `searchable()` passes
                // the same id so that the SERVER excludes it from the search
                // too, which is where cycle safety belongs - see
                // CatalogueQueries::searchCoreEntities().
                ->searchable('parent', $row !== null ? (int) $row['id'] : null)
                ->withValue((string) ($row['parent_id'] ?? $defaultParent ?? ''))
                ->help(sprintf(
                    'Where this sits in the tree. A %s can belong to %s. Changing it moves the '
                    . 'whole subtree and recounts every counter on both the old and the new parent.',
                    $type,
                    $this->humanList($parentTypes)
                ));
        }

        if ($isProgramme) {
            $fields[] = Field::number('position', 'Position')
                ->withValue($row['position'] ?? null)
                ->range(0)
                ->narrow()
                ->help('Orders this among its siblings. Blank sorts by first broadcast date, then title.');
        }

        // INHERITED FROM THE PARENT ON A NEW ONE. An episode belongs to the
        // same channel as the brand it is under - that is what being under it
        // means - and asking an author to say so again is asking them to
        // repeat the parent they have just chosen. They can still change it;
        // this is the default, not a rule, which is why it is a preselected
        // value and not a hidden field.
        $inherited = '';
        if ($row === null && $defaultParent) {
            $parentRow = $this->catalogue()->coreEntity((int) $defaultParent);
            $inherited = (string) ($parentRow['master_brand_id'] ?? '');
        }

        $fields[] = Field::select('master_brand', 'Master brand', $this->catalogue()->masterBrandChoices())
            ->withValue((string) ($row['master_brand_id'] ?? $inherited))
            ->narrow()
            ->help($isItem
                // See VersionController::warnIfAudioCannotPlay() for the whole
                // story; this is the one place an editor is looking when it
                // matters.
                ? 'What this is attributed to. Supplies the network and the branding. An AUDIO '
                    . 'episode will NOT show a player without one whose "audio can be played on '
                    . 'the site" is ticked, however available it is.'
                : 'What this is attributed to. Supplies the network, and the branding the public '
                    . 'pages use.');

        // -- Synopses ------------------------------------------------------
        //
        // Three lengths, all stored NOT NULL, each used in a different place.
        // Naming the place is what stops them being written as three
        // paraphrases of each other.
        $fields[] = Field::textarea('short_synopsis', 'Short synopsis')
            ->section('Synopses')
            ->maxLength(255)
            ->rows(2)
            ->withValue($row['short_synopsis'] ?? '')
            ->help('One sentence. Used in listings, search results and the page description meta tag.');

        $fields[] = Field::textarea('medium_synopsis', 'Medium synopsis')
            ->rows(3)
            ->withValue($row['medium_synopsis'] ?? '')
            ->help('A paragraph. Used on promotions and in the episode guide.');

        $fields[] = Field::textarea('long_synopsis', 'Long synopsis')
            ->rows(6)
            ->withValue($row['long_synopsis'] ?? '')
            ->help('The full description, shown on the programme page itself.');

        // -- Presentation ---------------------------------------------------
        $fields[] = Field::select('image', 'Image', $this->catalogue()->imageChoices())
            ->searchable('picture')
            ->section('Presentation')
            ->withValue((string) ($row['image_id'] ?? ''))
            ->help('Inherited from the parent when blank. Or upload a new one below.');

        $fields[] = Field::file('image_upload', 'Upload a picture')
            ->section('Presentation')
            ->accept($this->imageAcceptAttribute())
            ->help('A new picture for this programme, added to Images too. Used instead of the one chosen above.');

        if ($isItem) {
            $fields[] = Field::select('media_type', 'Media type', [
                MediaTypeEnum::AUDIO => 'Audio',
                MediaTypeEnum::VIDEO => 'Video',
            ])
                ->withValue((string) ($row['media_type'] ?? ''))
                ->narrow()
                ->help('Set automatically when a file is attached to a version. Overriding it changes which player is used.');

            $fields[] = Field::number('duration', 'Duration (seconds)')
                ->withValue($row['duration'] ?? null)
                ->range(0)
                ->narrow()
                ->help('Taken from the version when one is attached.');

            $fields[] = Field::date('release_date', 'Release date')
                ->withValue($this->dateOnly($row['release_date'] ?? null))
                ->narrow()
                ->help('For things with no broadcast - a film, a web-only clip.');
        }

        if ($isContainer) {
            $fields[] = Field::number('expected_child_count', 'Expected children')
                ->withValue($row['expected_child_count'] ?? null)
                ->range(0)
                ->narrow()
                ->help('How many episodes or series this is expected to end up with. Editorial, '
                    . 'not counted: the rebuild never touches it. Shown as "1 of 6".');
        }

        $fields[] = Field::checkbox('is_embargoed', 'Embargoed')
            ->withValue((bool) ($row['is_embargoed'] ?? false))
            ->help('Hidden from every public page, including search and schedules. Admin still shows it.');

        if ($isProgramme) {
            $fields[] = Field::checkbox('has_supporting_content', 'Has supporting content')
                ->withValue((bool) ($row['has_supporting_content'] ?? false))
                ->help('Marks that there are articles, galleries or clips worth linking to.');
        }

        // -- Podcast --------------------------------------------------------
        //
        // The podcast feed and the "Podcast" section in the programme nav are
        // both gated on is_podcastable, which is an editorial decision rather
        // than something derivable: a programme can have downloadable audio
        // and still not be offered as a feed.
        if ($isPodcastable) {
            $podcast = $row !== null ? $this->podcastRow((int) $row['id']) : null;

            $fields[] = Field::checkbox('is_podcastable', 'Offer as a podcast')
                ->section('Podcast')
                ->withValue((bool) ($row['is_podcastable'] ?? false))
                ->help('Adds the Podcast section to this programme\'s navigation and turns on its '
                    . 'RSS feed at /programmes/<pid>/episodes/downloads.rss.');

            // THE VALUES ARE THE ONES THAT HAVE A TRANSLATED STRING, which
            // is not a detail: templates/podcast/podcast.html.twig renders
            // `tr('updated_' ~ podcast.frequency)`, and a msgid with no
            // translation renders as itself. The keys that exist in all
            // thirty locales are `updated_daily`, `updated_weekly`,
            // `updated_monthly`, `updated_occasionally` and `updated_oneoff`.
            // `occasional` and `fortnightly` were offered here and neither
            // had one, so choosing either put "Updated: updated_occasional"
            // on the public page - and `occasional` was the default the
            // podcast quick-add used, so it was EVERY podcast made with the
            // primary button. "Fortnightly" is gone rather than translated,
            // because inventing a string for thirty locales is not something
            // this change can verify.
            $fields[] = Field::select('podcast_frequency', 'Frequency', [
                'daily' => 'Daily',
                'weekly' => 'Weekly',
                'monthly' => 'Monthly',
                'occasionally' => 'Occasionally',
                'oneoff' => 'One-off',
            ])
                ->withValue((string) ($podcast['frequency'] ?? ''))
                ->narrow()
                ->help('Published in the feed so a client knows how often to poll.');

            // A SELECT OVER THE FIVE ANSWERS THE PAGE CAN STATE, and not a
            // number, because `podcast.availability` has exactly ONE reader
            // in this application: one line of
            // templates/podcast/podcast.html.twig, which turns it into a
            // PERIOD. The RSS feed does not consult it at all.
            //
            // So the field as it was, "Episodes kept", `range(0, 9999)`,
            // helped "how many recent episodes the feed carries", was wrong
            // three times over: it is not a count, nothing enforces it, and
            // 9994 of the 9995 values it accepted rendered the label
            // "Episodes available:" followed by nothing. `-1`, which is the
            // value for "indefinitely", was below the minimum and so could
            // not be chosen at all.
            //
            // Expressing the constraint in the author's terms rather than
            // leaving it to leak out as a blank on the public page is
            // principle 6.
            $fields[] = Field::select('podcast_availability', 'Episodes stay available for', [
                '-1' => 'Indefinitely',
                '7' => '1 week',
                '14' => '2 weeks',
                '30' => '1 month',
                '60' => '2 months',
            ])
                ->withValue(isset($podcast['availability']) ? (string) $podcast['availability'] : '')
                ->narrow()
                ->help('Stated on the podcast\'s own page. Nothing enforces it - no episode is '
                    . 'removed from the feed - so it is a statement of intent to a listener.');
        }

        return $this->form('programme_' . $type, $fields);
    }

    /**
     * Move the submitted values onto the entity.
     *
     * Everything that is a plain column; the pid and the title are handled by
     * the caller, and the denormalised columns are nobody's business here -
     * Denormaliser owns them.
     */
    private function apply(CoreEntity $entity, Form $form, string $type): void
    {
        $entity->setShortSynopsis($form->getString('short_synopsis'));
        $entity->setMediumSynopsis($form->getString('medium_synopsis'));
        $entity->setLongSynopsis($form->getString('long_synopsis'));
        $entity->setIsEmbargoed($form->getBool('is_embargoed'));

        if ($form->has('parent')) {
            $parentId = $this->parentIdOf($form);
            $parent = $parentId ? $this->em()->find(CoreEntity::class, $parentId) : null;
            // The materialized-path listener reads the parent on persist, and
            // Denormaliser recomputes ancestry and tleo_id afterwards either
            // way, so this one assignment moves the whole subtree.
            $entity->setParent($parent instanceof CoreEntity ? $parent : null);
        }

        $image = $form->getInt('image');
        $entity->setImage($image ? $this->em()->find(Image::class, $image) : null);

        $masterBrand = $form->getInt('master_brand');
        if ($masterBrand) {
            $entity->setMasterBrand($this->em()->find(MasterBrand::class, $masterBrand));
        } elseif ($entity->getId() === null && $entity->getParent() instanceof CoreEntity) {
            // THE SAME INHERITANCE, FOR THE WAYS IN THAT HAVE NO FIELD: the
            // "Add an episode" panel on a programme page asks for a title and
            // nothing else, and a new row with no master brand has no network
            // and no branding, which on an audio episode also means no
            // player. Only on a CREATE - blanking the field on something that
            // exists is an author saying "none", and must stay possible.
            $entity->setMasterBrand($entity->getParent()->getMasterBrand());
        } else {
            $entity->setMasterBrand(null);
        }

        if ($entity instanceof Programme) {
            $entity->setPosition($form->getInt('position'));
            if ($form->has('has_supporting_content')) {
                $entity->setHasSupportingContent($form->getBool('has_supporting_content'));
            }
        }

        if ($entity instanceof ProgrammeItem) {
            $mediaType = $form->getString('media_type');
            $entity->setMediaType($mediaType !== '' ? $mediaType : MediaTypeEnum::UNKNOWN);
            $entity->setDuration($form->getInt('duration'));
            $releaseDate = $form->getDate('release_date');
            $entity->setReleaseDate($releaseDate === null
                ? null
                : new PartialDate(
                    (int) $releaseDate->format('Y'),
                    (int) $releaseDate->format('m'),
                    (int) $releaseDate->format('d')
                ));
        }

        if ($entity instanceof ProgrammeContainer) {
            $entity->setExpectedChildCount($form->getInt('expected_child_count'));
        }

        // Collection carries IsPodcastableMethodsTrait but is a Group, not a
        // ProgrammeContainer, so the two capabilities do not travel together.
        if ($entity instanceof ProgrammeContainer || $entity instanceof Collection) {
            $entity->setIsPodcastable($form->getBool('is_podcastable'));
            $this->applyPodcast($entity, $form);
        }
    }

    /**
     * The `podcast` row is 1:1 with a core entity and carries only the feed's
     * publishing metadata, so Admin edits it on the programme's own form
     * rather than making it a separate screen nobody would find.
     */
    private function applyPodcast(CoreEntity $entity, Form $form): void
    {
        if (!$form->has('podcast_frequency')) {
            return;
        }

        $frequency = $form->getString('podcast_frequency');
        $availability = $form->getInt('podcast_availability');

        /** @var Podcast|null $podcast */
        $podcast = $this->em()->getRepository(Podcast::class)->findOneBy(['coreEntity' => $entity]);

        if ($frequency === '' && $availability === null) {
            if ($podcast !== null) {
                $this->em()->remove($podcast);
            }

            return;
        }

        // The fallbacks are PodcastQuickAdd's, so that a podcast made with
        // the primary button and one made on this form agree - and both are
        // values the public page can state in words.
        if ($podcast === null) {
            $podcast = new Podcast(
                $entity,
                $frequency ?: PodcastQuickAdd::DEFAULT_FREQUENCY,
                $availability ?? PodcastQuickAdd::DEFAULT_AVAILABILITY,
                false,
                false
            );
            $this->em()->persist($podcast);

            return;
        }

        $podcast->setFrequency($frequency ?: PodcastQuickAdd::DEFAULT_FREQUENCY);
        $podcast->setAvailability($availability ?? PodcastQuickAdd::DEFAULT_AVAILABILITY);
    }

    /** @return array<string, mixed>|null */
    private function podcastRow(int $coreEntityId): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT frequency, availability FROM podcast WHERE core_entity_id = :id',
            ['id' => $coreEntityId]
        );

        return is_array($row) ? $row : null;
    }

    private function parentIdOf(Form $form): int
    {
        return $form->has('parent') ? (int) $form->getInt('parent') : 0;
    }

    /** @return array<int, array<string, mixed>> */
    private function children(int $id): array
    {
        return $this->em()->getConnection()->fetchAll(
            'SELECT id, pid, type, title, position FROM core_entity WHERE parent_id = :id'
            . ' ORDER BY position, title',
            ['id' => $id]
        );
    }

    private function dateOnly(?string $value): string
    {
        if ($value === null || $value === '' || strpos($value, '0000-00-00') === 0) {
            return '';
        }

        return substr($value, 0, 10);
    }

    /** @param string[] $types */
    private function humanList(array $types): string
    {
        $labels = array_map(function (string $type): string {
            return strtolower(CatalogueQueries::ENTITY_TYPES[$type] ?? $type);
        }, $types);

        if (count($labels) === 1) {
            return 'a ' . $labels[0];
        }

        $last = array_pop($labels);

        return 'a ' . implode(', a ', $labels) . ' or a ' . $last;
    }
}
