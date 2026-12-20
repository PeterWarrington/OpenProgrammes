<?php
declare(strict_types = 1);

namespace App\Admin\Controller\Api;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Editorial\BlockFactory;
use App\Admin\Editorial\BlockPayload;
use App\Admin\Editorial\BlockTypes;
use App\Admin\Editorial\DocumentFactory;
use App\Admin\Editorial\DocumentStore;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The editor's JSON API.
 *
 * ===================== HOW IT IS PROTECTED ================================
 *
 * By being under `/admin`, and by nothing else. App\Admin\Security
 * \AdminFirewallSubscriber is a deny-by-default rule on the path prefix,
 * running at `kernel.request` priority 64 - BEFORE the router - so an
 * unauthenticated request to any of these paths is refused without a route
 * ever being matched, and a path under /admin that does not exist is refused
 * rather than 404'd. A new endpoint is protected by existing. There is no
 * list to add it to and nothing to forget.
 *
 * CSRF IS NOT AUTOMATIC HERE and that is the one real difference from the
 * form screens. App\Admin\Form\Form::handle() checks the token for a posted
 * form; a JSON endpoint has no Form, so every mutating action below calls
 * AdminAuthenticator::isCsrfTokenValid() itself, against
 * `X-CSRF-Token` or a `_token` member of the body. GET endpoints do not,
 * because they change nothing. The token is one per session and the editor
 * shell is handed it in the page.
 *
 * ===================== SHAPES =============================================
 *
 * Everything the editor needs about a page comes back from ONE GET, and a
 * save is ONE POST of the whole document. Not a REST resource per block:
 * reordering blocks across two columns, adding a row and editing a paragraph
 * is one editorial action, and a dozen chatty requests that can half-fail is
 * a worse model of it than one request in a transaction.
 *
 * Client-side ids: a row or block the editor has just made has no database
 * id, so it carries a `key` the client invents. The save maps keys to the ids
 * it creates and hands the mapping back inside the re-read document, so the
 * editor's next save addresses real rows. A block names its row by `rowKey`,
 * which may be either.
 *
 * STRING IDS. JSON hands over `"81"` where a form hands over `81`, and this
 * is the exact shape of the one real bug the Admin core wave found - a
 * getInt() that accepted only a real int silently dropped every relationship
 * on every form. Everything here is coerced explicitly through intOrNull().
 */
class EditorApiController extends AdminJsonController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            DocumentStore::class,
            DocumentFactory::class,
            BlockPayload::class,
            BlockFactory::class,
        ]);
    }

    /**
     * What kinds of block exist, and the rules the editor validates against
     * before it bothers the server.
     */
    public function palette(): JsonResponse
    {
        return $this->json([
            'palette' => BlockTypes::describe(),
            'slots' => [
                ['value' => DocumentStore::SLOT_PRIMARY, 'label' => 'Main column'],
                ['value' => DocumentStore::SLOT_SECONDARY, 'label' => 'Side column'],
                ['value' => DocumentStore::SLOT_ONWARD, 'label' => 'Onward journey'],
            ],
            // Pids are generated, never typed - but a block refers to a clip,
            // a gallery or a picture BY pid, so the editor needs the rule to
            // mark a mistyped one before a save.
            'pidPattern' => '^[0-9b-df-hj-np-tv-z]{8,15}$',
            'allowedHtml' => [
                'tags' => ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'h6', 'a'],
                'note' => 'Everything else is removed when it is saved. The list matches exactly '
                    . 'what the public page renders.',
            ],
        ]);
    }

    public function document(int $id): JsonResponse
    {
        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->json(['error' => 'No such page.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->read($document));
    }

    /**
     * Save the whole document: its own fields, its rows, its blocks and its
     * key facts, in one transaction.
     *
     * Not called `save()`: AdminController::save() is the flush-then-
     * denormalise method every write goes through, and an action of that name
     * here would be a signature clash with it.
     */
    public function saveDocument(Request $request, int $id): JsonResponse
    {
        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->json(['error' => 'No such page.'], Response::HTTP_NOT_FOUND);
        }

        $body = $this->body($request);
        if ($body === null) {
            return $this->json(['error' => 'That was not JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        // Rows and blocks are the page's whole body, sent as a pair. A save
        // that leaves both out changes the document's own fields only; it is
        // NOT a request to empty the page (an absent list used to be read as
        // an empty one, which deleted every block). One without the other
        // cannot be applied safely, so it is refused.
        $hasRows = array_key_exists('rows', $body);
        $hasBlocks = array_key_exists('blocks', $body);
        if ($hasRows !== $hasBlocks) {
            return $this->json(
                ['error' => 'Rows and blocks are saved together: send both, or neither.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $connection = $this->documents()->connection();
        $connection->beginTransaction();

        try {
            $this->applyDocument($id, $document, (array) ($body['document'] ?? []));
            $rowIds = [];
            $blockIds = [];
            if ($hasRows) {
                $rowIds = $this->applyRows($id, (array) $body['rows']);
                $blockIds = $this->applyBlocks($id, $document, (array) $body['blocks'], $rowIds);
            }

            if ($document['type'] === DocumentStore::TYPE_PROFILE && isset($body['keyFacts'])) {
                $this->documents()->replaceKeyFacts($id, (array) $body['keyFacts']);
            }

            $connection->commit();
        } catch (InvalidArgumentException $e) {
            $connection->rollBack();

            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        $saved = $this->documents()->find($id);
        if ($saved === null) {
            return $this->json(['error' => 'The page vanished while it was being saved.'], 409);
        }

        // The response is the STORED document, read back, plus the key =>
        // id mapping. The editor replaces its own state with this, which is
        // what makes the round trip honest: whatever the sanitiser removed is
        // gone on screen too, immediately, rather than appearing to have been
        // kept until the page is reloaded.
        return $this->json($this->read($saved) + [
            'saved' => true,
            'rowKeys' => $rowIds,
            'blockKeys' => $blockIds,
        ]);
    }

    public function state(Request $request, int $id): JsonResponse
    {
        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->json(['error' => 'No such page.'], Response::HTTP_NOT_FOUND);
        }

        $body = $this->body($request) ?? [];
        $refusal = $this->refuseWithoutCsrf($request, $body);
        if ($refusal !== null) {
            return $refusal;
        }

        $state = ($body['state'] ?? '') === DocumentStore::STATE_PUBLISHED
            ? DocumentStore::STATE_PUBLISHED
            : DocumentStore::STATE_DRAFT;

        $this->documents()->setState($id, $state);

        $saved = $this->documents()->find($id);

        return $this->json($saved === null ? ['error' => 'Gone.'] : $this->read($saved));
    }

    // ===================================================================

    /**
     * The whole document, as the editor consumes it.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function read(array $document): array
    {
        $id = (int) $document['id'];
        $model = $this->get(DocumentFactory::class)->summary($document);

        // Every block, built into its domain object in bulk - one query per
        // kind of referenced entity rather than one per block; see
        // BlockFactory::buildAll(). They are built here so that each block's
        // `html` can be the markup its PUBLIC template emits.
        //
        // That `html` is the whole reason the editor has no block markup of
        // its own. Its node views put this string in the page, so a change to
        // a block's Twig template changes what the editor shows in the same
        // commit, and the editing surface cannot drift from the published
        // one - which is the bug this wave was asked to fix.
        $rows = $this->documents()->blocksOf($id);
        $built = $this->get(BlockFactory::class)->buildAll($rows);

        $blocks = [];
        foreach ($rows as $row) {
            $type = (string) $row['block_type'];
            $payload = DocumentStore::decode($row['payload']);
            $blockId = (int) $row['id'];
            $primary = (string) $row['slot'] !== DocumentStore::SLOT_SECONDARY;
            $blocks[] = [
                'id' => $blockId,
                'key' => 'b' . $blockId,
                'rowKey' => $row['row_group_id'] === null ? null : 'r' . (int) $row['row_group_id'],
                'slot' => (string) $row['slot'],
                'position' => (int) $row['position'],
                'type' => $type,
                'editable' => BlockTypes::exists($type),
                'label' => BlockTypes::label($type),
                'summary' => BlockTypes::exists($type)
                    ? $this->get(BlockPayload::class)->summarise($type, $payload)
                    : 'This kind of block cannot be edited here.',
                'payload' => $payload,
                'html' => isset($built[$blockId])
                    ? $this->renderView('admin/wysiwyg/_block.html.twig', [
                        'content_block' => $built[$blockId],
                        'in_primary_column' => $primary,
                    ])
                    : '',
            ];
        }

        $rows = [];
        foreach ($this->documents()->rowGroupsOf($id) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'key' => 'r' . (int) $row['id'],
                'position' => (int) $row['position'],
            ];
        }

        $keyFacts = [];
        foreach ($this->documents()->keyFactsOf($id) as $fact) {
            $keyFacts[] = [
                'title' => (string) $fact['title'],
                'answer' => (string) $fact['answer'],
                'url' => (string) ($fact['url'] ?? ''),
            ];
        }

        $publicPath = $this->generateUrl(
            $document['type'] === DocumentStore::TYPE_ARTICLE ? 'programme_article' : 'programme_profile',
            ['key' => $model->getKey(), 'slug' => $model->getSlug()]
        );

        return [
            'document' => [
                'id' => $id,
                'type' => (string) $document['type'],
                'title' => (string) $document['title'],
                'state' => (string) $document['state'],
                'contentId' => (string) $document['content_id'],
                'profileType' => $document['profile_type'] === null ? null : (string) $document['profile_type'],
                'shortSynopsis' => (string) ($document['short_synopsis'] ?? ''),
                'longSynopsis' => (string) ($document['long_synopsis'] ?? ''),
                'tagline' => (string) ($document['tagline'] ?? ''),
                'imagePid' => (string) ($document['image_pid'] ?? ''),
                'portraitImagePid' => (string) ($document['portrait_image_pid'] ?? ''),
                'brandingId' => (string) ($document['branding_id'] ?? ''),
                'parentPid' => (string) ($document['parent_pid'] ?? ''),
                'projectSpace' => (string) $document['project_space'],
                'position' => (int) $document['position'],
                'groupSize' => $document['group_size'] === null ? null : (int) $document['group_size'],
                'parentId' => $document['parent_id'] === null ? null : (int) $document['parent_id'],
                'programmeId' => $this->programmeIdFor((string) ($document['parent_pid'] ?? '')),
                // Both the live address and the preview of it, because which
                // one is useful depends on the state and the editor shows the
                // right one rather than making the reader work it out.
                'publicPath' => $publicPath,
                'previewPath' => $publicPath . '?preview=true',
            ],
            'rows' => $rows,
            'blocks' => $blocks,
            'keyFacts' => $keyFacts,
            'choices' => [
                'programmes' => $this->choiceList(
                    $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES))
                ),
                'parents' => $this->choiceList(
                    $this->documents()->parentChoices(DocumentStore::TYPE_PROFILE, $id)
                ),
                'pictures' => $this->pictureChoices(),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $document the row as it is NOW
     * @param array<string, mixed> $input
     */
    private function applyDocument(int $id, array $document, array $input): void
    {
        if (!$input) {
            return;
        }

        $values = [];

        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if ($title === '') {
                throw new InvalidArgumentException('A page needs a title.');
            }
            $values['title'] = mb_substr($title, 0, 255);
        }
        foreach ([
            'shortSynopsis' => 'short_synopsis',
            'longSynopsis' => 'long_synopsis',
            'tagline' => 'tagline',
            'brandingId' => 'branding_id',
        ] as $from => $column) {
            if (array_key_exists($from, $input)) {
                $values[$column] = trim((string) $input[$from]);
            }
        }
        foreach (['imagePid' => 'image_pid', 'portraitImagePid' => 'portrait_image_pid'] as $from => $column) {
            if (array_key_exists($from, $input)) {
                $values[$column] = strtolower(trim((string) $input[$from]));
            }
        }
        if (array_key_exists('position', $input)) {
            $values['position'] = max(0, (int) $this->intOrNull($input['position']));
        }
        if (array_key_exists('groupSize', $input)) {
            $values['group_size'] = $this->intOrNull($input['groupSize']);
        }
        if (array_key_exists('profileType', $input) && $document['type'] === DocumentStore::TYPE_PROFILE) {
            $values['profile_type'] = $input['profileType'] === 'group' ? 'group' : 'individual';
        }
        if (array_key_exists('parentId', $input) && $document['type'] === DocumentStore::TYPE_PROFILE) {
            $parentId = $this->intOrNull($input['parentId']);
            // A profile cannot be its own parent, and a cycle would make the
            // ancestor walk spin on a public page.
            $values['parent_id'] = $parentId === $id ? null : $parentId;
        }
        if (array_key_exists('programmeId', $input)) {
            $programmeId = $this->intOrNull($input['programmeId']);
            /** @var CoreEntity|null $programme */
            $programme = $programmeId === null ? null : $this->em()->find(CoreEntity::class, $programmeId);
            if ($programmeId !== null && !$programme instanceof CoreEntity) {
                throw new InvalidArgumentException('That programme no longer exists.');
            }
            $values['parent_pid'] = $programme === null ? null : (string) $programme->getPid();
            if ($programme !== null) {
                $values['project_space'] = $this->syncProjectSpace($programme);
            }
        }

        if ($values) {
            $this->documents()->updateDocument($id, $values);
        }
    }

    /**
     * Reconcile the rows the editor sent with the rows in the database.
     *
     * @param array[] $input
     * @return array<string, int> client key => row id
     */
    private function applyRows(int $documentId, array $input): array
    {
        $existing = [];
        foreach ($this->documents()->rowGroupsOf($documentId) as $row) {
            $existing[(int) $row['id']] = true;
        }

        $keys = [];
        $kept = [];
        $position = 0;

        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ($row['key'] ?? '');
            $id = $this->intOrNull($row['id'] ?? null);

            if ($id !== null && isset($existing[$id])) {
                $this->documents()->connection()->update(
                    'admin_document_row_group',
                    ['position' => $position],
                    ['id' => $id]
                );
                $kept[$id] = true;
            } else {
                $id = $this->documents()->insertRowGroup($documentId, $position);
                $kept[$id] = true;
            }

            if ($key !== '') {
                $keys[$key] = $id;
            }
            $keys['r' . $id] = $id;
            $position++;
        }

        foreach (array_keys($existing) as $id) {
            if (!isset($kept[$id])) {
                // Its blocks go with it by foreign key. The editor has just
                // been told what it is deleting; the server does not
                // second-guess that.
                $this->documents()->deleteRowGroup($id);
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $document
     * @param array[] $input
     * @param array<string, int> $rowIds
     * @return array<string, int> client key => block id
     */
    private function applyBlocks(int $documentId, array $document, array $input, array $rowIds): array
    {
        $existing = [];
        foreach ($this->documents()->blocksOf($documentId) as $row) {
            $existing[(int) $row['id']] = (string) $row['block_type'];
        }

        $payloads = $this->get(BlockPayload::class);
        $keys = [];
        $kept = [];
        $position = 0;

        foreach ($input as $block) {
            if (!is_array($block)) {
                continue;
            }

            $id = $this->intOrNull($block['id'] ?? null);
            $type = (string) ($block['type'] ?? '');
            if ($id !== null && isset($existing[$id])) {
                // A block's kind is fixed: its fields are different and
                // reinterpreting one payload as another type would quietly
                // empty it.
                $type = $existing[$id];
            }
            if (!BlockTypes::exists($type)) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is not a kind of block this editor can save.',
                    $type
                ));
            }

            $slot = (string) ($block['slot'] ?? DocumentStore::SLOT_PRIMARY);
            $slot = $this->slotFor($document, $slot);

            $rowKey = $block['rowKey'] ?? null;
            $rowGroupId = null;
            if ($document['type'] === DocumentStore::TYPE_ARTICLE) {
                $rowGroupId = is_string($rowKey) ? ($rowIds[$rowKey] ?? null) : null;
                if ($rowGroupId === null) {
                    // Every block of an article belongs to a row. Rather than
                    // refuse, put it in the first one - and make one if there
                    // is none, which is what lets an editor add a paragraph
                    // without first learning that an article is rows.
                    $rowGroupId = $rowIds ? (int) reset($rowIds) : $this->documents()->insertRowGroup(
                        $documentId,
                        $this->documents()->nextRowGroupPosition($documentId)
                    );
                    $rowIds['r' . $rowGroupId] = $rowGroupId;
                }
            }

            $payload = $payloads->normalise($type, (array) ($block['payload'] ?? []));

            if ($id !== null && isset($existing[$id])) {
                $this->documents()->updateBlock($id, $payload);
                $this->documents()->moveBlock($id, $rowGroupId, $slot, $position);
                $kept[$id] = true;
            } else {
                $id = $this->documents()->insertBlock(
                    $documentId,
                    $rowGroupId,
                    $slot,
                    $position,
                    $type,
                    $payload
                );
                $kept[$id] = true;
            }

            $key = (string) ($block['key'] ?? '');
            if ($key !== '') {
                $keys[$key] = $id;
            }
            $keys['b' . $id] = $id;
            $position++;
        }

        foreach (array_keys($existing) as $id) {
            if (!isset($kept[$id])) {
                $this->documents()->deleteBlock($id);
            }
        }

        return $keys;
    }

    /** @param array<string, mixed> $document */
    private function slotFor(array $document, string $slot): string
    {
        if ($document['type'] === DocumentStore::TYPE_ARTICLE) {
            return $slot === DocumentStore::SLOT_SECONDARY
                ? DocumentStore::SLOT_SECONDARY
                : DocumentStore::SLOT_PRIMARY;
        }

        return $slot === DocumentStore::SLOT_ONWARD
            ? DocumentStore::SLOT_ONWARD
            : DocumentStore::SLOT_PRIMARY;
    }

    /**
     * See App\Admin\Controller\DocumentController::syncProjectSpace() - the
     * same invariant, because both editors write the same rows.
     */
    private function syncProjectSpace(CoreEntity $programme): string
    {
        $options = $programme->getOptions();
        $options = is_array($options) ? $options : [];
        $declared = $options['project_space'] ?? '';

        if (is_string($declared) && $declared !== '') {
            return $declared;
        }

        $options['project_space'] = 'programmes';
        $programme->setOptions($options);
        $this->save([(int) $programme->getId()]);

        return 'programmes';
    }

    private function programmeIdFor(string $parentPid): ?int
    {
        if ($parentPid === '') {
            return null;
        }

        $id = $this->documents()->connection()->fetchColumn(
            'SELECT id FROM core_entity WHERE pid = :pid',
            ['pid' => $parentPid]
        );

        return $id === false || $id === null ? null : (int) $id;
    }

    /**
     * Pictures, as the editor's picker consumes them: pid, title and the
     * address of a small rendering, so a picker can show the picture rather
     * than a pid.
     *
     * @return array[]
     */
    private function pictureChoices(): array
    {
        $pictures = [];
        $rows = $this->documents()->connection()->fetchAll(
            'SELECT pid, title, extension FROM image ORDER BY id DESC LIMIT 200'
        );
        foreach ($rows as $row) {
            $pictures[] = [
                'pid' => (string) $row['pid'],
                'title' => (string) $row['title'],
                'thumbnail' => $this->thumbnail((string) $row['pid'], (string) $row['extension']),
            ];
        }

        return $pictures;
    }

    /**
     * @param array<string, string> $choices
     * @return array[]
     */
    private function choiceList(array $choices): array
    {
        $list = [];
        foreach ($choices as $value => $label) {
            $list[] = ['value' => (string) $value, 'label' => $label];
        }

        return $list;
    }

    // body(), refuseWithoutCsrf() and intOrNull() now live ONCE, in
    // App\Admin\Controller\Api\AdminJsonController. Three copies of a CSRF
    // check is three places for one of them to be forgotten.

    private function documents(): DocumentStore
    {
        return $this->get(DocumentStore::class);
    }
}
