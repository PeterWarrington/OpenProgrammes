<?php
declare(strict_types = 1);

namespace App\Admin\Controller\Api;

use App\Admin\Editorial\BlockFactory;
use App\Admin\Editorial\BlockPayload;
use App\Admin\Editorial\BlockTypes;
use App\Admin\Editorial\DocumentStore;
use App\Admin\Wysiwyg\NavConfiguration;
use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Promotion;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the editing surface posts back: one field at a time, the navigation,
 * and "render this block for me".
 *
 * ===================== ONE FIELD AT A TIME, AND WHY ======================
 *
 * The document API (App\Admin\Controller\Api\EditorApiController) posts a
 * WHOLE document in one transaction, because reordering blocks across two
 * columns and editing a paragraph is one editorial action. The fields this
 * controller writes are the opposite case: a programme's title, its synopses,
 * a promotion's headline. Each is a complete thought on its own, each is
 * written by clicking somewhere else on the page, and batching them would
 * mean inventing a "save" button for a surface whose entire point is that
 * there is nothing to remember to press.
 *
 * ===================== THE RENDERER THAT ISN'T HERE ======================
 *
 * `renderBlock` renders ONE content block using the REAL public template, via
 * App\Admin\Editorial\BlockFactory and the same `ds2013('contentBlock', ...)`
 * call `templates/articles/show.html.twig` makes. That is what the block
 * editor's node views display.
 *
 * This matters more than it looks. The alternative - a React component per
 * block type that draws what a promotion or a table looks like - is a SECOND
 * RENDERER, and a second renderer drifts from the first the first time
 * anybody touches a Twig file. The reported bug ("the wysiwyg preview doesn't
 * work correctly but previewing does show it correctly") was exactly that
 * drift. So there is no block markup in the JavaScript at all: the editor
 * asks the server what a block looks like and puts the answer in the page.
 *
 * ===================== PROTECTION ========================================
 *
 * Under `/admin`, so App\Admin\Security\AdminFirewallSubscriber has already
 * refused anybody who is not signed in before the router ran. CSRF is checked
 * here, by hand, on every mutation, against `X-CSRF-Token` or a `_token`
 * member of the body - Form::handle() cannot do it for a JSON body.
 */
class InlineApiController extends AdminJsonController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            BlockFactory::class,
            BlockPayload::class,
            DocumentStore::class,
            NavConfiguration::class,
            ProgrammeCacheReset::class,
        ]);
    }

    /**
     * Write one plain-text value.
     *
     * PLAIN text. Everything this endpoint writes is rendered escaped by the
     * public templates, so there is no HTML to store and nothing for the
     * sanitiser to do - which is why extending inline editing to programme
     * pages did not widen App\Admin\Editorial\HtmlSanitiser's job by one tag.
     * Rich HTML stays confined to the two content-block fields that have
     * always had it.
     */
    public function field(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        [$kind, $id] = $this->subject((string) ($body['subject'] ?? ''));
        $field = (string) ($body['field'] ?? '');
        $value = $body['value'] ?? '';
        $value = is_scalar($value) ? (string) $value : '';

        try {
            switch ($kind) {
                case 'document':
                    return $this->json($this->documentField((int) $id, $field, $value));
                case 'programme':
                case 'gallery':
                    return $this->json($this->programmeField((int) $id, $field, $value));
                case 'promotion':
                    return $this->json($this->promotionField($id, $field, $value));
                case 'nav':
                case 'site':
                case 'schedule':
                    return $this->json(
                        ['error' => 'There is nothing on this page that is stored as text.'],
                        Response::HTTP_UNPROCESSABLE_ENTITY
                    );
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['error' => 'Nothing here owns that.'], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * The pictures, for the chooser inside the editor.
     *
     * Deliberately the only "choices" call. A chooser that offers programmes,
     * services and master brands from one endpoint is a database browser, and
     * the whole argument of this wave is that a person editing a page should
     * not be shown one.
     *
     * It answers with a thumbnail address per picture, because nobody
     * recognises a picture by a reference - the form screens offer a select
     * reading "The towpath at dawn (p9000029)" and that is the thing being
     * replaced.
     */
    public function choices(Request $request): JsonResponse
    {
        return $this->json([
            'pictures' => $this->pictureList(),
            'accepts' => implode(',', array_values($this->media()->acceptedTypes(MediaKind::IMAGE))),
            'maxBytes' => $this->media()->getMaxUploadBytes(),
        ]);
    }

    /**
     * Add a picture to the library, from inside the editor.
     *
     * ===================== WHY UPLOADING IS HERE ============================
     *
     * Because the alternative is leaving the page. An author placing a picture
     * block who finds the picture is not in the library has to go to another
     * screen, create it, come back and find their place again - and an editor
     * that does that to people ends up with half-finished pages in it.
     *
     * ===================== AND WHY IT IS STILL THE LIBRARY ==================
     *
     * An `image` row is SHARED. It is referenced by pid from programmes,
     * galleries, promotions and content blocks, and more than one of them can
     * point at the same picture. So this is not "a picture belonging to this
     * page": it adds one picture to the one library and hands back its
     * reference. The chooser's browse list and this are two ways into the same
     * set of rows, and the only thing that has moved is where the person is
     * standing when they use them.
     *
     * Storage is App\Media\MediaUploader's, called and not reimplemented. It
     * also corrects the row's `extension` to whatever was actually uploaded,
     * which matters because the extension is in the URL every page has
     * already rendered.
     */
    public function addPicture(Request $request): JsonResponse
    {
        $token = (string) ($request->headers->get('X-CSRF-Token') ?? $request->request->get('_token', ''));
        if (!$this->auth()->isCsrfTokenValid($token)) {
            return $this->json(
                ['error' => 'This page has been open a long time and its session token has '
                    . 'expired. Reload it; nothing was saved.'],
                Response::HTTP_FORBIDDEN
            );
        }

        $file = $request->files->get('file');
        if ($file === null) {
            return $this->json(['error' => 'No file arrived.'], Response::HTTP_BAD_REQUEST);
        }

        $title = $this->plain((string) $request->request->get('title', ''), 255);
        if ($title === '') {
            // The alt text is the picture's name here. A library of pictures
            // called "image1.jpg" is a library nobody can choose from.
            $title = $this->plain(pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME), 255);
        }
        if ($title === '') {
            return $this->json(
                ['error' => 'Give the picture a short description first - it is what a reader '
                    . 'hears if they cannot see it, and it is how you will find it again.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $image = new Image($this->pids()->generate('image'), $title);
        $image->setType('standard');
        $this->em()->persist($image);
        // Flushed BEFORE the upload: MediaUploader names the stored file after
        // the image's pid and extension, so the row has to exist first.
        $this->em()->flush();

        try {
            $this->media()->attachToImage($image, $file, ['flush' => true]);
        } catch (MediaException $e) {
            // The row is kept. A correctly described picture with no file is
            // recoverable; losing the description is not, and the message
            // says what to do next.
            return $this->json(
                ['error' => $e->getMessage(), 'pictures' => $this->pictureList()],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return $this->json([
            'picture' => [
                'id' => (string) (int) $image->getId(),
                'pid' => (string) $image->getPid(),
                'title' => $image->getTitle(),
                'thumbnail' => $this->thumbnail((string) $image->getPid(), (string) $image->getExtension()),
            ],
            'pictures' => $this->pictureList(),
        ]);
    }

    /**
     * Throw away the cached domain objects after a write.
     *
     * `cache.programmes` keeps mapped entities for 120 seconds, which is
     * right for a public page and wrong immediately after somebody has
     * changed one. Without this, an author renames a programme, looks at the
     * public page and sees the old name for up to two minutes - and "what you
     * see is what a reader gets" stops being true, which is the entire claim
     * this surface makes.
     *
     * See App\Admin\Wysiwyg\ProgrammeCacheReset for why the whole pool goes
     * rather than selected keys.
     */
    private function forgetCachedProgrammes(): void
    {
        $this->get(ProgrammeCacheReset::class)->clear();
    }

    /** @return array[] */
    private function pictureList(): array
    {
        $rows = $this->em()->getConnection()->fetchAll(
            'SELECT id, pid, title, extension FROM image ORDER BY id DESC LIMIT 200'
        );

        $pictures = [];
        foreach ($rows as $row) {
            $pictures[] = [
                'id' => (string) (int) $row['id'],
                'pid' => (string) $row['pid'],
                'title' => (string) $row['title'],
                'thumbnail' => $this->thumbnail((string) $row['pid'], (string) $row['extension']),
            ];
        }

        return $pictures;
    }

    /**
     * One content block, rendered by the public template that renders it on
     * the published page.
     *
     * `column` is which of an article's two columns the block is in, because
     * App\Ds2013\Presenters\Domain\ContentBlock\content_block.html.twig picks
     * a different set of classes for each and a block that looked like a
     * main-column block while it sat in the side column would be a lie of
     * exactly the kind this endpoint exists to prevent.
     */
    public function renderBlock(Request $request): JsonResponse
    {
        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        $type = (string) ($body['type'] ?? '');
        if (!BlockTypes::exists($type)) {
            return $this->json(
                ['error' => 'That is not a kind of block this site has.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $payload = $this->get(BlockPayload::class)->normalise($type, (array) ($body['payload'] ?? []));
        $primary = (string) ($body['column'] ?? 'primary') !== 'secondary';

        return $this->json([
            'type' => $type,
            // The NORMALISED payload goes back, so a value the sanitiser
            // changed is corrected on screen as it is typed rather than at
            // the next reload.
            'payload' => $payload,
            'html' => $this->renderBlockHtml($type, $payload, $primary),
        ]);
    }

    /**
     * The navigation configuration. GET to read it, POST to replace it.
     *
     * See App\Admin\Wysiwyg\NavConfiguration for what it can and cannot do.
     * One POST replaces the whole strip for one scope, for the same reason
     * the document API posts a whole document.
     */
    public function nav(Request $request): JsonResponse
    {
        /** @var NavConfiguration $nav */
        $nav = $this->get(NavConfiguration::class);
        $pid = trim((string) $request->query->get('pid', ''));

        if ($request->getMethod() === 'GET') {
            return $this->json([
                'sections' => array_map(
                    function (string $key): array {
                        return ['section' => $key, 'label' => NavConfiguration::SECTION_LABELS[$key]];
                    },
                    NavConfiguration::SECTIONS
                ),
                'items' => $nav->all($pid === '' ? null : $pid),
                'scope' => $pid === '' ? 'everywhere' : $pid,
            ]);
        }

        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        $scope = trim((string) ($body['scope'] ?? ''));
        $scope = ($scope === '' || $scope === 'everywhere') ? null : $scope;

        $nav->replace($scope, (array) ($body['items'] ?? []));

        return $this->json([
            'items' => $nav->all($scope),
            'scope' => $scope ?? 'everywhere',
            'saved' => true,
        ]);
    }

    // ===================================================================

    /**
     * @return array<string, mixed>
     */
    private function documentField(int $id, string $field, string $value): array
    {
        /** @var DocumentStore $store */
        $store = $this->get(DocumentStore::class);
        if ($store->find($id) === null) {
            throw new InvalidArgumentException('That page no longer exists.');
        }

        $columns = [
            'title' => ['column' => 'title', 'max' => 255, 'required' => true],
            'shortSynopsis' => ['column' => 'short_synopsis', 'max' => 500, 'required' => false],
            'longSynopsis' => ['column' => 'long_synopsis', 'max' => 2000, 'required' => false],
            'tagline' => ['column' => 'tagline', 'max' => 255, 'required' => false],
        ];

        if (!isset($columns[$field])) {
            throw new InvalidArgumentException('That is not something this page stores.');
        }

        $rules = $columns[$field];
        $clean = $this->plain($value, $rules['max']);
        if ($rules['required'] && $clean === '') {
            throw new InvalidArgumentException('A page needs a title.');
        }

        $store->updateDocument($id, [$rules['column'] => $clean]);

        return ['ok' => true, 'value' => $clean];
    }

    /**
     * @return array<string, mixed>
     */
    private function programmeField(int $id, string $field, string $value): array
    {
        /** @var CoreEntity|null $entity */
        $entity = $this->em()->find(CoreEntity::class, $id);
        if (!$entity instanceof CoreEntity) {
            throw new InvalidArgumentException('That is no longer in the catalogue.');
        }

        $reload = false;

        switch ($field) {
            case 'title':
                $clean = $this->plain($value, 255);
                if ($clean === '') {
                    throw new InvalidArgumentException('It needs a title.');
                }
                $entity->setTitle($clean);
                break;
            case 'searchTitle':
                $entity->setSearchTitle($this->plain($value, 255));
                break;
            case 'shortSynopsis':
                $clean = $this->plain($value, 255);
                $entity->setShortSynopsis($clean);
                break;
            case 'mediumSynopsis':
                $clean = $this->plain($value, 1000);
                $entity->setMediumSynopsis($clean);
                break;
            case 'longSynopsis':
                $clean = $this->plain($value, 4000);
                $entity->setLongSynopsis($clean);
                break;
            case 'image':
                // A picture choice, not text: the whole page has to come back
                // because the image appears in several renderings at several
                // sizes and patching one of them in place would leave the
                // others showing the old one.
                $imageId = $this->intOrNull($value);
                /** @var Image|null $image */
                $image = $imageId === null ? null : $this->em()->find(Image::class, $imageId);
                if ($imageId !== null && !$image instanceof Image) {
                    throw new InvalidArgumentException('That picture is no longer here.');
                }
                $entity->setImage($image);
                $reload = true;
                break;
            default:
                throw new InvalidArgumentException('That is not something this stores.');
        }

        // EVERY write goes through save(): it flushes and then brings the
        // denormalised columns the public read queries filter and sort on
        // back in line. A title change moves nothing, but an inline editor
        // that was right about that and wrong about the next field would be
        // the hardest kind of bug to find - rows correct and invisible.
        $this->save([$id]);
        $this->forgetCachedProgrammes();

        return ['ok' => true, 'value' => $this->currentProgrammeValue($entity, $field), 'reload' => $reload];
    }

    /**
     * A featured item (a `promotion` row).
     *
     * Addressed BY PID, not by row id, because the domain object the public
     * template renders exposes a pid and not a database id - and inventing a
     * way to get one into the template would be putting a database id in the
     * markup of a public page, which is exactly the kind of leak this wave is
     * supposed to be removing. `promotion:p0abcdef` it is.
     *
     * @param string $id a pid, or a row id for anything that has one to hand
     * @return array<string, mixed>
     */
    private function promotionField(string $id, string $field, string $value): array
    {
        $promotion = null;
        if (preg_match('/^\d+$/', $id) === 1) {
            $promotion = $this->em()->find(Promotion::class, (int) $id);
        } else {
            $promotion = $this->em()->getRepository(Promotion::class)->findOneBy(['pid' => $id]);
        }

        if (!$promotion instanceof Promotion) {
            throw new InvalidArgumentException('That featured item is no longer here.');
        }

        switch ($field) {
            case 'title':
                $clean = $this->plain($value, 255);
                if ($clean === '') {
                    throw new InvalidArgumentException('It needs a title.');
                }
                $promotion->setTitle($clean);
                break;
            case 'shortSynopsis':
                $promotion->setShortSynopsis($this->plain($value, 255));
                break;
            case 'mediumSynopsis':
                $promotion->setMediumSynopsis($this->plain($value, 1000));
                break;
            case 'longSynopsis':
                $promotion->setLongSynopsis($this->plain($value, 4000));
                break;
            default:
                throw new InvalidArgumentException('That is not something a featured item stores.');
        }

        // The promotion's CONTEXT is the programme whose `promotions_count`
        // decides whether the panel renders at all, so that is the id whose
        // denormalisation can have moved - not the promotion's own.
        $context = $promotion->getContext();
        $this->save($context === null ? [] : [(int) $context->getId()]);
        $this->forgetCachedProgrammes();

        return ['ok' => true, 'value' => $this->plain($value, 4000)];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function renderBlockHtml(string $type, array $payload, bool $primary): string
    {
        $block = $this->get(BlockFactory::class)->build($type, $payload, []);

        if ($block === null) {
            return '';
        }

        return $this->renderView('admin/wysiwyg/_block.html.twig', [
            'content_block' => $block,
            'in_primary_column' => $primary,
        ]);
    }

    private function currentProgrammeValue(CoreEntity $entity, string $field): string
    {
        switch ($field) {
            case 'title':
                return (string) $entity->getTitle();
            case 'searchTitle':
                return (string) $entity->getSearchTitle();
            case 'shortSynopsis':
                return (string) $entity->getShortSynopsis();
            case 'mediumSynopsis':
                return (string) $entity->getMediumSynopsis();
            case 'longSynopsis':
                return (string) $entity->getLongSynopsis();
        }

        return '';
    }

    // Every helper these methods use - body(), refuseWithoutCsrf(),
    // plain(), subject() and intOrNull() - now lives ONCE, in
    // App\Admin\Controller\Api\AdminJsonController. Three copies of a CSRF
    // check is three places for one of them to be forgotten, and the one
    // that is forgotten is the hole.
}
