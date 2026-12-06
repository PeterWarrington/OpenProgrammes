<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Editorial\BlockForm;
use App\Admin\Editorial\BlockPayload;
use App\Admin\Editorial\BlockTypes;
use App\Admin\Editorial\DocumentFactory;
use App\Admin\Editorial\DocumentStore;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages: the articles and profiles that make up the editorial side of the
 * site.
 *
 * Called "Pages" throughout, never "iSite". That name survives only as the
 * internal seam it already was - the `App\ExternalApi\Isite\Domain\*` classes
 * and the two `app.isite.*_service.class` parameters - because every
 * presenter and template is built on it. Nothing an editor reads says it.
 *
 * ===================== WHAT AN EDITOR SEES ================================
 *
 * A page is a title, a programme it belongs to, and a stack of blocks. The
 * schema under it has four tables and the domain model has row groups, file
 * ids, GUIDs and project spaces; none of those are asked for:
 *
 *   the GUID and the file id are GENERATED on create and shown as read-only
 *   technical detail, like a pid
 *   the project space is DERIVED from the parent programme, and set on the
 *   programme when it has none, because both Show controllers 404 a page
 *   whose project space disagrees with its programme's
 *   row groups are created on demand by "Add a row", and an article with no
 *   rows gets its first one with its first block
 *
 * ===================== DENORMALISATION ====================================
 *
 * Editorial content touches NONE of the twenty denormalised columns
 * App\Admin\Denormalisation\Denormaliser maintains: pages are not core
 * entities, they are not counted by any aggregate, and no read query filters
 * or sorts on their existence. So these screens do not extend the
 * Denormaliser, and the only place they call save() is where they write an
 * OPTION onto a programme - a real core-entity write, which goes through the
 * same path as every other one.
 *
 * The programme navigation does need to know whether a programme has pages,
 * and that is one indexed COUNT in
 * DocumentStore::publishedCountsForProgramme(), called by
 * App\Branding\BrandingPlaceholderResolver - not a stored counter. A counter
 * would be a twenty-first denormalised column maintained by a different
 * service, for a query that costs nothing.
 */
class DocumentController extends AdminController
{
    /**
     * The tenant a page belongs to when its programme does not already name
     * one. Project space was an external content system's tenant id; this
     * installation has one site, so one value, and it exists because the
     * domain objects and the Show controllers' cross-site guard require it.
     */
    private const DEFAULT_PROJECT_SPACE = 'programmes';

    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            DocumentStore::class,
            DocumentFactory::class,
            BlockPayload::class,
            BlockForm::class,
        ]);
    }

    // ===================================================================
    // Documents
    // ===================================================================

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $type = (string) $request->query->get('type', '');
        $search = trim((string) $request->query->get('q', ''));

        $result = $this->documents()->adminList(
            in_array($type, [DocumentStore::TYPE_ARTICLE, DocumentStore::TYPE_PROFILE], true) ? $type : null,
            $search,
            $page
        );

        return $this->renderAdmin('admin/document/index.html.twig', [
            'admin_section' => 'documents',
            'admin_title' => 'Pages',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'perPage' => CatalogueQueries::PER_PAGE,
            'type' => $type,
            'search' => $search,
        ]);
    }

    public function new(Request $request): Response
    {
        $type = (string) $request->query->get('type', DocumentStore::TYPE_ARTICLE);
        if (!in_array($type, [DocumentStore::TYPE_ARTICLE, DocumentStore::TYPE_PROFILE], true)) {
            $type = DocumentStore::TYPE_ARTICLE;
        }

        $form = $this->buildDocumentForm($type, null);

        if ($form->handle($request)) {
            $programme = $this->programmeFrom($form);
            // BEFORE the insert, not after: a refused address must not leave
            // a document behind that the author did not get told about.
            $keyFacts = $this->keyFactsFrom($form, $type);
            if ($keyFacts !== null && ($programme !== null || $form->getInt('programme') === null)) {
                $contentId = $this->generateContentId();
                $id = $this->documents()->insertDocument([
                    'type' => $type,
                    'content_id' => $contentId,
                    // A file id is only ever matched exactly, so the GUID
                    // with the type in front of it is as good a handle as the
                    // opaque one the external system issued, and it is
                    // readable in a query.
                    'file_id' => $type . '-' . $contentId,
                    'project_space' => $this->resolveProjectSpace($programme),
                ] + $this->documentValues($form, $type));

                if ($programme !== null) {
                    $this->syncProjectSpace($programme);
                }

                // Key facts are part of the same form, so they have to be
                // saved by the same submit: a create that silently dropped
                // them would look like the field did not work.
                $this->documents()->replaceKeyFacts($id, $keyFacts);

                $this->notice(sprintf(
                    'Created the %s "%s". It is a draft: nothing is public until you publish it.',
                    $type === DocumentStore::TYPE_ARTICLE ? 'article' : 'profile',
                    $form->getString('title')
                ));

                // ONTO THE PAGE, NOT BACK TO THE FORM. Making a page is the
                // step before writing it, and this used to land on the
                // settings screen - so every new page cost its author an
                // extra click to reach the one place the words go. Creating a
                // PROGRAMME has always landed on its own page
                // (ProgrammeController::create), and a document is the same
                // idea: the editor is the page.
                return $this->redirectToRoute('admin_document_editor', ['id' => $id]);
            }
        }

        return $this->renderAdmin('admin/document/form.html.twig', [
            'admin_section' => 'documents',
            'admin_title' => $type === DocumentStore::TYPE_ARTICLE ? 'New article' : 'New profile',
            'form' => $form,
            'document' => null,
            'type' => $type,
            'action' => $this->generateUrl('admin_document_new', ['type' => $type]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        $document = $this->documents()->find($id);
        if ($document === null) {
            $this->problem('That page no longer exists.');

            return $this->redirectToRoute('admin_documents');
        }

        $type = (string) $document['type'];
        $form = $this->buildDocumentForm($type, $document);

        if ($form->handle($request)) {
            $programme = $this->programmeFrom($form);
            $keyFacts = $this->keyFactsFrom($form, $type);
            if ($keyFacts !== null && ($programme !== null || $form->getInt('programme') === null)) {
                $values = $this->documentValues($form, $type);
                $values['project_space'] = $this->resolveProjectSpace(
                    $programme,
                    (string) $document['project_space']
                );
                $this->documents()->updateDocument($id, $values);

                if ($programme !== null) {
                    $this->syncProjectSpace($programme);
                }

                $this->documents()->replaceKeyFacts($id, $keyFacts);

                $this->notice(sprintf('Saved "%s".', $form->getString('title')));

                return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
            }
        }

        return $this->renderAdmin('admin/document/form.html.twig', [
            'admin_section' => 'documents',
            'admin_title' => (string) $document['title'],
            'form' => $form,
            'document' => $document,
            'type' => $type,
            'blocks' => $this->blockSummaries($id),
            'rowGroups' => $this->documents()->rowGroupsOf($id),
            'publicUrl' => $this->publicUrl($document),
            'action' => $this->generateUrl('admin_document_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
        }

        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->redirectToRoute('admin_documents');
        }

        $this->documents()->deleteDocument($id);
        $this->notice(sprintf(
            'Deleted "%s" and everything on it. Any page that listed it as a parent is now '
            . 'without one.',
            (string) $document['title']
        ));

        return $this->redirectToRoute('admin_documents');
    }

    /**
     * Publish or unpublish.
     *
     * The whole publishing workflow, because the read contract already had
     * the flag for it: `IsiteService::getByContentId($guid, $preview)`. A
     * draft is invisible on its public URL and visible on the same URL with
     * `?preview=true`, so what is reviewed is the real page rendered by the
     * real templates rather than an approximation of it.
     *
     * Saving a published page publishes the change immediately - there is one
     * stored version of a page, not a draft and a live copy. That is a
     * deliberate limit rather than an oversight: two versions needs a
     * revision table, a diff and a "what is live" indicator on every screen,
     * and none of that is worth having half-built.
     */
    public function state(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing changed.');

            return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
        }

        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->redirectToRoute('admin_documents');
        }

        $publish = $request->request->get('state') === DocumentStore::STATE_PUBLISHED;
        $this->documents()->setState($id, $publish ? DocumentStore::STATE_PUBLISHED : DocumentStore::STATE_DRAFT);

        if ($publish) {
            $url = $this->publicUrl($document);
            $this->notice(sprintf(
                '"%s" is published%s',
                (string) $document['title'],
                $url === null ? '.' : ' at ' . $url . '.'
            ));
        } else {
            $this->notice(sprintf(
                '"%s" is back to a draft. Its public address now says it cannot be found; add '
                . '?preview=true to see it.',
                (string) $document['title']
            ));
        }

        return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
    }

    // ===================================================================
    // Rows and blocks
    // ===================================================================

    public function newRow(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was added.');

            return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
        }

        $document = $this->documents()->find($id);
        if ($document === null) {
            return $this->redirectToRoute('admin_documents');
        }

        $this->documents()->insertRowGroup($id, $this->documents()->nextRowGroupPosition($id));
        $this->notice('Added a row. A row has a main column and a side column; blocks go in '
            . 'either.');

        return $this->redirectToRoute('admin_document_edit', ['id' => $id]);
    }

    public function deleteRow(Request $request, int $id): Response
    {
        $row = $this->documents()->connection()->fetchAssoc(
            'SELECT id, document_id FROM admin_document_row_group WHERE id = :id',
            ['id' => $id]
        );
        if (!is_array($row)) {
            return $this->redirectToRoute('admin_documents');
        }

        $documentId = (int) $row['document_id'];

        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_document_edit', ['id' => $documentId]);
        }

        $this->documents()->deleteRowGroup($id);
        $this->notice('Deleted the row and the blocks in it.');

        return $this->redirectToRoute('admin_document_edit', ['id' => $documentId]);
    }

    public function newBlock(Request $request, int $id): Response
    {
        $document = $this->documents()->find($id);
        if ($document === null) {
            $this->problem('That page no longer exists.');

            return $this->redirectToRoute('admin_documents');
        }

        $type = (string) $request->query->get('block', BlockTypes::PROSE);
        if (!BlockTypes::exists($type)) {
            $type = BlockTypes::PROSE;
        }

        $form = $this->buildBlockForm($document, $type, null, $request);

        if ($form->handle($request)) {
            $slot = $form->getString('slot');
            // A profile's block form has no row field at all: its blocks are
            // a flat list. Asking a Form for a field it does not have throws.
            $rowGroupId = $this->resolveRowGroup(
                $document,
                $form->has('row_group') ? $form->getInt('row_group') : null,
                $slot
            );

            $payload = $this->payloads()->normalise(
                $type,
                $this->blockForms()->submitted($type, $form)
            );

            $blockId = $this->documents()->insertBlock(
                $id,
                $rowGroupId,
                $slot,
                $this->documents()->nextBlockPosition($id, $rowGroupId, $slot),
                $type,
                $payload
            );

            $this->notice(sprintf(
                'Added a %s block. %s',
                strtolower(BlockTypes::label($type)),
                $this->sanitiserNote($type, $payload)
            ));

            return $this->redirectToRoute('admin_document_block_edit', ['id' => $blockId]);
        }

        return $this->renderAdmin('admin/document/block.html.twig', [
            'admin_section' => 'documents',
            'admin_title' => 'New ' . strtolower(BlockTypes::label($type)) . ' block',
            'form' => $form,
            'document' => $document,
            'blockRow' => null,
            'blockType' => $type,
            'palette' => BlockTypes::describe(),
            'action' => $this->generateUrl('admin_document_block_new', ['id' => $id, 'block' => $type]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function editBlock(Request $request, int $id): Response
    {
        $block = $this->documents()->findBlock($id);
        if ($block === null) {
            $this->problem('That block no longer exists.');

            return $this->redirectToRoute('admin_documents');
        }

        $document = $this->documents()->find((int) $block['document_id']);
        if ($document === null) {
            return $this->redirectToRoute('admin_documents');
        }

        $type = (string) $block['block_type'];
        if (!BlockTypes::exists($type)) {
            $this->problem(sprintf(
                'This block is of type "%s", which Admin cannot edit and the public page leaves '
                . 'off. Delete it, or point the type at something this application can render.',
                $type
            ));

            return $this->redirectToRoute('admin_document_edit', ['id' => $document['id']]);
        }

        $form = $this->buildBlockForm($document, $type, $block, $request);

        if ($form->handle($request)) {
            $payload = $this->payloads()->normalise(
                $type,
                $this->blockForms()->submitted($type, $form)
            );

            $this->documents()->updateBlock($id, $payload);

            $slot = $form->getString('slot');
            $rowGroupId = $this->resolveRowGroup(
                $document,
                $form->has('row_group') ? $form->getInt('row_group') : null,
                $slot
            );
            $this->documents()->moveBlock(
                $id,
                $rowGroupId,
                $slot,
                $form->getInt('position') ?? (int) $block['position']
            );

            $this->notice(sprintf('Saved the block. %s', $this->sanitiserNote($type, $payload)));

            return $this->redirectToRoute('admin_document_block_edit', ['id' => $id]);
        }

        return $this->renderAdmin('admin/document/block.html.twig', [
            'admin_section' => 'documents',
            'admin_title' => BlockTypes::label($type) . ' block',
            'form' => $form,
            'document' => $document,
            'blockRow' => $block,
            'blockType' => $type,
            'palette' => BlockTypes::describe(),
            'action' => $this->generateUrl('admin_document_block_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function deleteBlock(Request $request, int $id): Response
    {
        $block = $this->documents()->findBlock($id);
        if ($block === null) {
            return $this->redirectToRoute('admin_documents');
        }

        $documentId = (int) $block['document_id'];

        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_document_edit', ['id' => $documentId]);
        }

        $this->documents()->deleteBlock($id);
        $this->notice('Deleted the block.');

        return $this->redirectToRoute('admin_document_edit', ['id' => $documentId]);
    }

    // ===================================================================

    private function documents(): DocumentStore
    {
        return $this->get(DocumentStore::class);
    }

    private function payloads(): BlockPayload
    {
        return $this->get(BlockPayload::class);
    }

    private function blockForms(): BlockForm
    {
        return $this->get(BlockForm::class);
    }

    /** @param array<string, mixed>|null $document */
    private function buildDocumentForm(string $type, ?array $document): Form
    {
        $isProfile = $type === DocumentStore::TYPE_PROFILE;

        $fields = [];

        if ($document !== null) {
            $fields[] = Field::readOnly('content_id', 'Reference', $document['content_id'])
                ->section('This page')
                ->narrow()
                ->help('Generated. The public address is this, written shorter.');
            $fields[] = Field::readOnly(
                'state_label',
                'State',
                $document['state'] === DocumentStore::STATE_PUBLISHED ? 'Published' : 'Draft'
            )->narrow();
        }

        $fields[] = Field::text('title', 'Title')
            ->required()
            ->maxLength(255)
            ->withValue($document['title'] ?? '')
            ->section('This page')
            ->help('Also makes the readable half of the address, so changing it changes the URL '
                . '- the old one redirects.');

        $fields[] = Field::select(
            'programme',
            'Belongs to',
            $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES))
        )
            ->searchable('programme')
            ->withValue($this->programmeIdFor($document))
            ->help('The programme whose Articles or Profiles section lists this. Leave it blank '
                . 'for a page that is only reachable by its own address.');

        if ($isProfile) {
            $fields[] = Field::select('profile_type', 'Kind', [
                'individual' => 'One person or subject',
                'group' => 'A group, listing its members',
            ])
                ->required()
                ->withValue($document['profile_type'] ?? 'individual')
                ->narrow()
                ->help('A group lists the profiles that name it as their parent.');

            $fields[] = Field::select(
                'parent',
                'Member of',
                $this->documents()->parentChoices(
                    DocumentStore::TYPE_PROFILE,
                    $document === null ? null : (int) $document['id']
                )
            )
                ->withValue((string) ($document['parent_id'] ?? ''))
                ->narrow()
                ->help('The group this profile belongs to, if any. Its siblings are listed '
                    . 'beside it.');

            $fields[] = Field::number('group_size', 'Members to list')
                ->withValue($document['group_size'] ?? null)
                ->range(0, 1000)
                ->narrow()
                ->help('How many members a group shows. Blank means as many as fit.');
        }

        $fields[] = Field::textarea('short_synopsis', 'Short synopsis')
            ->rows(2)
            ->maxLength(255)
            ->withValue($document['short_synopsis'] ?? '')
            ->section('Text')
            ->help('One line, shown wherever this page is listed.');

        if ($isProfile) {
            $fields[] = Field::textarea('long_synopsis', 'Long synopsis')
                ->rows(5)
                ->withValue($document['long_synopsis'] ?? '')
                ->help('The opening text of the profile itself.');

            $fields[] = Field::text('tagline', 'Tagline')
                ->maxLength(255)
                ->withValue($document['tagline'] ?? '')
                ->help('A short line under the title.');
        }

        $fields[] = Field::text('image_pid', 'Picture pid')
            ->maxLength(15)
            ->withValue($document['image_pid'] ?? '')
            ->narrow()
            ->section('Pictures')
            ->help('The pid of a picture in the library - the Pictures section lists them.');

        if ($isProfile) {
            $fields[] = Field::text('portrait_image_pid', 'Portrait picture pid')
                ->maxLength(15)
                ->withValue($document['portrait_image_pid'] ?? '')
                ->narrow()
                ->help('Used where the layout wants a tall picture. Falls back to the one above.');
        }

        $fields[] = Field::number('position', 'Order')
            ->withValue($document['position'] ?? 0)
            ->range(0, 100000)
            ->narrow()
            ->section('Listing')
            ->help('Lower sorts first within a programme\'s list. Equal positions sort by title.');

        $fields[] = Field::text('branding_id', 'Branding id')
            ->maxLength(32)
            ->withValue($document['branding_id'] ?? '')
            ->narrow()
            ->help('Overrides the page\'s colours. Blank uses the programme\'s.');

        if ($isProfile) {
            $fields[] = Field::textarea('key_facts', 'Key facts')
                ->rows(6)
                ->withValue($this->keyFactsText($document))
                ->section('Key facts')
                ->help('One per line, columns separated by a pipe (|): label | value | optional '
                    . 'address. An address is either a path beginning / or a full one beginning '
                    . 'http:// or https://; the profile page turns the value into a link to it. '
                    . 'They can also be edited, and reordered, on the page itself.');
        }

        return $this->form('document_' . $type, $fields);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed>|null $block
     */
    private function buildBlockForm(array $document, string $type, ?array $block, Request $request): Form
    {
        $payload = $block === null ? [] : DocumentStore::decode($block['payload']);
        $isArticle = $document['type'] === DocumentStore::TYPE_ARTICLE;

        $fields = [];

        if ($isArticle) {
            $rowChoices = [];
            foreach ($this->documents()->rowGroupsOf((int) $document['id']) as $index => $rowGroup) {
                $rowChoices[(string) $rowGroup['id']] = 'Row ' . ($index + 1);
            }

            $fields[] = Field::select('row_group', 'Row', $rowChoices)
                ->withValue((string) ($block['row_group_id'] ?? $request->query->get('row', '')))
                ->narrow()
                ->section('Where it goes')
                ->help($rowChoices
                    ? 'Which row of the article this block sits in.'
                    : 'This article has no rows yet; saving will make one.');

            $fields[] = Field::select('slot', 'Column', [
                DocumentStore::SLOT_PRIMARY => 'Main column',
                DocumentStore::SLOT_SECONDARY => 'Side column',
            ])
                ->required()
                ->withValue((string) ($block['slot'] ?? $request->query->get('slot', DocumentStore::SLOT_PRIMARY)))
                ->narrow()
                ->help('The main column is wide; the side column is narrow and striped.');
        } else {
            $fields[] = Field::select('slot', 'Where', [
                DocumentStore::SLOT_PRIMARY => 'In the body',
                DocumentStore::SLOT_ONWARD => 'At the end, as the onward journey',
            ])
                ->required()
                ->withValue((string) ($block['slot'] ?? DocumentStore::SLOT_PRIMARY))
                ->narrow()
                ->section('Where it goes')
                ->help('A profile has one onward-journey block, shown after everything else.');
        }

        if ($block !== null) {
            $fields[] = Field::number('position', 'Order')
                ->withValue((int) $block['position'])
                ->range(0, 100000)
                ->narrow()
                ->help('Lower sorts first within the column.');
        }

        foreach ($this->blockForms()->fields($type, $payload) as $field) {
            $fields[] = $field;
        }

        return $this->form('block_' . $type, $fields);
    }

    /** @return array<string, mixed> */
    private function documentValues(Form $form, string $type): array
    {
        $values = [
            'title' => $form->getString('title'),
            'short_synopsis' => $form->getString('short_synopsis'),
            'image_pid' => strtolower($form->getString('image_pid')),
            'branding_id' => $form->getString('branding_id'),
            'position' => $form->getInt('position') ?? 0,
            'parent_pid' => null,
        ];

        $programme = $this->programmeFrom($form);
        if ($programme !== null) {
            $values['parent_pid'] = (string) $programme->getPid();
        }

        if ($type === DocumentStore::TYPE_PROFILE) {
            $values['profile_type'] = $form->getString('profile_type') === 'group'
                ? 'group'
                : 'individual';
            $values['long_synopsis'] = $form->getString('long_synopsis');
            $values['tagline'] = $form->getString('tagline');
            $values['portrait_image_pid'] = strtolower($form->getString('portrait_image_pid')) ?: null;
            $values['group_size'] = $form->getInt('group_size');
            $values['parent_id'] = $form->has('parent') ? $form->getInt('parent') : null;
        }

        return $values;
    }

    /**
     * The key facts textarea, read back into records.
     *
     * NULL means "do not save this submission": a fact's address was one
     * DocumentStore::assertKeyFactUrl() refuses, and the message is on the
     * field. It is returned rather than thrown because this is reached from
     * inside `if ($form->handle(...))` and a document must not be inserted
     * and then rejected - the caller falls through to re-rendering the form,
     * which is what every other validation failure here does.
     *
     * @return array[]|null
     */
    private function keyFactsFrom(Form $form, string $type): ?array
    {
        if ($type !== DocumentStore::TYPE_PROFILE || !$form->has('key_facts')) {
            return [];
        }

        $facts = [];
        foreach (preg_split('/\r\n|\r|\n/', $form->getString('key_facts')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $cells = array_map('trim', explode('|', $line));
            $facts[] = [
                'title' => $cells[0] ?? '',
                'answer' => $cells[1] ?? '',
                'url' => $cells[2] ?? '',
            ];
        }

        foreach ($facts as $fact) {
            try {
                DocumentStore::assertKeyFactUrl((string) $fact['url']);
            } catch (InvalidArgumentException $e) {
                $form->addError('key_facts', $e->getMessage());

                return null;
            }
        }

        return $facts;
    }

    /** @param array<string, mixed>|null $document */
    private function keyFactsText(?array $document): string
    {
        if ($document === null) {
            return '';
        }

        $lines = [];
        foreach ($this->documents()->keyFactsOf((int) $document['id']) as $fact) {
            $cells = [(string) $fact['title'], (string) $fact['answer']];
            if (($fact['url'] ?? '') !== '') {
                $cells[] = (string) $fact['url'];
            }
            $lines[] = implode(' | ', $cells);
        }

        return implode("\n", $lines);
    }

    private function programmeFrom(Form $form): ?CoreEntity
    {
        $id = $form->getInt('programme');
        if ($id === null) {
            return null;
        }

        $programme = $this->em()->find(CoreEntity::class, $id);
        if (!$programme instanceof CoreEntity) {
            $form->addError('programme', 'That programme no longer exists. Pick another.');

            return null;
        }

        return $programme;
    }

    /** @param array<string, mixed>|null $document */
    private function programmeIdFor(?array $document): string
    {
        if ($document === null || ($document['parent_pid'] ?? '') === '') {
            return '';
        }

        $id = $this->documents()->connection()->fetchColumn(
            'SELECT id FROM core_entity WHERE pid = :pid',
            ['pid' => $document['parent_pid']]
        );

        return $id === false || $id === null ? '' : (string) $id;
    }

    /**
     * A page's project space: whatever its programme already declares, or the
     * installation's default.
     */
    private function resolveProjectSpace(?CoreEntity $programme, string $existing = ''): string
    {
        if ($programme !== null) {
            $options = $programme->getOptions();
            $declared = is_array($options) ? ($options['project_space'] ?? null) : null;
            if (is_string($declared) && $declared !== '') {
                return $declared;
            }
        }

        return $existing !== '' ? $existing : self::DEFAULT_PROJECT_SPACE;
    }

    /**
     * Make sure the programme declares the project space its pages use.
     *
     * Both Show controllers compare the page's project space with the
     * programme's `project_space` OPTION and 404 on a mismatch - that guard
     * stopped one tenant's pages appearing under another tenant's programme.
     * With one site there is one tenant, but the guard is in a controller
     * these screens are not allowed to change, so the invariant is maintained
     * here instead. A programme whose option is unset would otherwise fail
     * the comparison against any non-empty value and its pages would 404 with
     * nothing on the page saying why.
     *
     * The option cascades to descendants (see the vendor OptionsMapper), so
     * setting it on a brand covers its episodes. This is a real core-entity
     * write, so it goes through save() like every other one.
     */
    private function syncProjectSpace(CoreEntity $programme): void
    {
        $options = $programme->getOptions();
        $options = is_array($options) ? $options : [];

        if (($options['project_space'] ?? '') === self::DEFAULT_PROJECT_SPACE) {
            return;
        }
        if (isset($options['project_space']) && is_string($options['project_space'])
            && $options['project_space'] !== ''
        ) {
            return;
        }

        $options['project_space'] = self::DEFAULT_PROJECT_SPACE;
        $programme->setOptions($options);

        $this->save([(int) $programme->getId()]);
    }

    /**
     * An article's blocks need a row to live in. Rather than refuse a block
     * because the article has no rows yet, make the first row with the first
     * block: an editor adding their first paragraph should not have to know
     * that an article is a list of two-column rows.
     *
     * @param array<string, mixed> $document
     */
    private function resolveRowGroup(array $document, ?int $rowGroupId, string $slot): ?int
    {
        if ($document['type'] !== DocumentStore::TYPE_ARTICLE) {
            // A profile's blocks are a flat list; a row would mean nothing.
            return null;
        }

        $rowGroups = $this->documents()->rowGroupsOf((int) $document['id']);

        if ($rowGroupId !== null) {
            foreach ($rowGroups as $rowGroup) {
                if ((int) $rowGroup['id'] === $rowGroupId) {
                    return $rowGroupId;
                }
            }
        }

        if ($rowGroups) {
            return (int) $rowGroups[0]['id'];
        }

        return $this->documents()->insertRowGroup(
            (int) $document['id'],
            $this->documents()->nextRowGroupPosition((int) $document['id'])
        );
    }

    /**
     * The blocks of a document, summarised for the list on the edit screen.
     *
     * @return array[]
     */
    private function blockSummaries(int $documentId): array
    {
        $summaries = [];
        foreach ($this->documents()->blocksOf($documentId) as $row) {
            $type = (string) $row['block_type'];
            $payload = DocumentStore::decode($row['payload']);
            $summaries[] = [
                'id' => (int) $row['id'],
                'rowGroupId' => $row['row_group_id'] === null ? null : (int) $row['row_group_id'],
                'slot' => (string) $row['slot'],
                'position' => (int) $row['position'],
                'type' => $type,
                'label' => BlockTypes::label($type),
                'known' => BlockTypes::exists($type),
                'title' => (string) ($payload['title'] ?? ''),
                'summary' => BlockTypes::exists($type)
                    ? $this->payloads()->summarise($type, $payload)
                    : 'Admin cannot edit this type; the public page leaves it off.',
            ];
        }

        return $summaries;
    }

    /**
     * Say so when the sanitiser actually removed something.
     *
     * A publishing tool that silently throws away an editor's markup trains
     * them to distrust it. This compares what was submitted with what was
     * stored and reports the difference, once, in the flash message.
     *
     * @param array<string, mixed> $payload
     */
    private function sanitiserNote(string $type, array $payload): string
    {
        if ($type !== BlockTypes::PROSE || !isset($payload['prose'])) {
            return '';
        }

        return 'Formatting is limited to paragraphs, headings, lists, bold, italic and links; '
            . 'anything else is removed when it is saved.';
    }

    /**
     * The public address of a page, or null when it has no title to slug.
     *
     * @param array<string, mixed> $document
     */
    private function publicUrl(array $document): ?string
    {
        $title = (string) $document['title'];
        if ($title === '') {
            return null;
        }

        $route = $document['type'] === DocumentStore::TYPE_ARTICLE
            ? 'programme_article'
            : 'programme_profile';

        // The slug is derived from the title exactly as BaseIsiteObject does
        // it, and the key from the content id exactly as the Show controllers
        // do - rather than building a second rule that can disagree.
        $factory = $this->get(DocumentFactory::class);
        $model = $factory->summary($document);

        return $this->generateUrl($route, [
            'key' => $model->getKey(),
            'slug' => $model->getSlug(),
        ]);
    }

    /**
     * A fresh GUID.
     *
     * random_bytes rather than uniqid: this is the document's public
     * identity, it appears in a URL, and a guessable one lets a draft be
     * found before it is published.
     */
    private function generateContentId(): string
    {
        do {
            $bytes = random_bytes(16);
            // Version 4, variant 1 - the shape IsiteKeyHelper's base
            // conversion expects (32 hex digits in five groups).
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $hex = bin2hex($bytes);
            $guid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
                . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
        } while ($this->documents()->contentIdExists($guid));

        return $guid;
    }
}
