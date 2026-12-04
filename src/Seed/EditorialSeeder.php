<?php
declare(strict_types = 1);

namespace App\Seed;

use App\Admin\Editorial\BlockPayload;
use App\Admin\Editorial\BlockTypes;
use App\Admin\Editorial\DocumentStore;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/**
 * The example FEATURE and PROFILES: one article and four profiles, hung off
 * the demo catalogue's TV programme.
 *
 * ONLY RUN BY `app:seed:catalogue --demo`. The default seed has no programmes
 * for these to hang off and a user installing this application has no use for
 * somebody else's example pages, so the default catalogue has none.
 *
 * ==================== WHY IT GOES THROUGH THE REAL WRITE PATH ==============
 *
 * Every block below is handed to App\Admin\Editorial\BlockPayload::normalise()
 * before it is stored, which is the same call Admin's editor and form screens
 * make. So the seeded payloads are byte-for-byte what an editor would have
 * produced: every field the block type declares is present, prose and FAQ
 * answers are run through App\Admin\Editorial\HtmlSanitiser, and a block
 * cannot be seeded in a shape the editor could not then read, reorder or
 * re-save. Writing the JSON by hand would make the seed a second definition of
 * a block's fields, drifting from BlockTypes.
 *
 * ========================= WHAT IT IS DEMONSTRATING =======================
 *
 * All NINE block types the editor offers appear at least once, which is the
 * point: this is the documentation for what the block editor can do, and it is
 * the page you open at /admin/edit/programmes/articles/... to see it working.
 *
 *   Text, Pull quote, Picture, Table, Links, Questions   the article
 *   Clips, Galleries, Promotions                         the article
 *   Text + onward Links                                  each profile
 *
 * The ARTICLE has row groups - ordered rows, each with a wide `primary` and a
 * narrow `secondary` column. The PROFILES have none: their blocks are a flat
 * list with `row_group_id` NULL, and `slot = 'onward'` marks the single
 * onward-journey block.
 *
 * Content ids are FIXED rather than random, unlike Admin's, because the public
 * URL is derived from the content id: a seed that produced a different URL
 * every time could not be written down in local/README.md. They are valid v4
 * GUIDs in shape, which is what App\Controller\Helpers\IsiteKeyHelper's base
 * conversion needs.
 */
class EditorialSeeder
{
    /** The demo programme all of this hangs off. */
    private const PARENT_PID = 'b006q2x0';

    /**
     * BOTH Show controllers 404 a page whose `project_space` differs from its
     * parent programme's `project_space` OPTION - a guard that once kept one
     * tenant's pages out of another's site, and that lives in a controller
     * this project does not change. With one site there is one tenant, so the
     * invariant is simply maintained: every document gets this value and so
     * does the programme it hangs off.
     *
     * This mirrors App\Admin\Controller\DocumentController, which does the
     * same thing on every save (its DEFAULT_PROJECT_SPACE). Miss it and the
     * page 404s with nothing on the page saying why - which is exactly what
     * happened the first time this seed ran.
     */
    private const PROJECT_SPACE = 'programmes';

    /**
     * The picture every document here uses.
     *
     * It is the first `image` row App\Seed\CatalogueSeeder's demo content
     * creates - the TV programme's own picture - and it has NO FILE, which is
     * deliberate: App\Controller\ImageController serves a flat placeholder at
     * whatever recipe is asked for when a row has no bytes, so the demo needs
     * no sample pictures in the repository.
     */
    private const IMAGE_PID = 'p9000001';

    private const ARTICLE_ID = '7f1c62b4-55a9-4d61-9d30-2c58f1ab7c40';
    private const PROFILE_GROUP_ID = '1a9f0d73-6b24-4e58-8c91-4df2a7b61e05';
    private const PROFILE_ONE_ID = '28c4e5f1-9a37-4b02-bd66-71e0c4a9f318';
    private const PROFILE_TWO_ID = '3b7d81a6-4c58-4f93-a2e7-5d6b093fc12a';
    private const PROFILE_THREE_ID = '4e2a93c8-7d16-4a85-b0f4-6c81de75a29b';

    /** @var DocumentStore */
    private $documents;

    /** @var BlockPayload */
    private $payload;

    /** @var EntityManagerInterface */
    private $entityManager;

    public function __construct(
        DocumentStore $documents,
        BlockPayload $payload,
        EntityManagerInterface $entityManager
    ) {
        $this->documents = $documents;
        $this->payload = $payload;
        $this->entityManager = $entityManager;
    }

    /**
     * @return int[] counts, for the command's report
     */
    public function seed(): array
    {
        $counts = ['articles' => 0, 'profiles' => 0, 'blocks' => 0, 'key facts' => 0];

        // Before anything is written: see the PROJECT_SPACE note.
        $this->syncProjectSpace();

        $counts['blocks'] += $this->seedArticle();
        $counts['articles']++;

        $groupId = $this->seedProfileGroup();
        $counts['profiles']++;
        $counts['blocks']++;

        foreach ($this->people() as $person) {
            $counts['blocks'] += $this->seedPerson($groupId, $person);
            $counts['profiles']++;
            $counts['key facts'] += count($person['facts']);
        }

        return $counts;
    }


    // ================================================================
    // The feature
    // ================================================================

    /**
     * ONE example feature, with every block type the editor offers in it.
     *
     * The prose is about this application rather than about an invented
     * programme: the point of the page is to show what a block looks like and
     * to give the editing checks a document to round-trip, and inventing a
     * magazine article to carry it is exactly the flouncy placeholder content
     * that was removed everywhere else.
     */
    private function seedArticle(): int
    {
        $id = $this->document(DocumentStore::TYPE_ARTICLE, self::ARTICLE_ID, [
            'title' => 'An Example Feature',
            'short_synopsis' => 'What the block editor can do, with one of every block on the page.',
            'image_pid' => self::IMAGE_PID,
            'position' => 0,
        ]);

        $blocks = 0;

        // ===================== WHY ONE COUNTER AND NOT 0,1,2 PER COLUMN ===
        //
        // `position` here is the position of a block IN THE DOCUMENT, not in
        // its column: one sequence running row by row, primary column before
        // secondary, which is exactly the order documentToApi() in
        // assets/js-admin/editor/serialise.js walks the tree and numbers the
        // blocks it sends. The editor is what writes this column in normal
        // use, so its convention is the convention, and the seed has to write
        // the same thing.
        //
        // This is the cause of the unreproducible `document-round-trip.sh`
        // failure on document 1 that was "seen twice, immediately after a
        // re-seed, then passed five times". It was never flaky. The seed
        // wrote per-column positions (0,1,2,3 / 0,1 / 0,1 / 0,1), the first
        // round trip rewrote them as the editor's 0-9, and the check - which
        // compares every stored field including `position` - saw them differ.
        // From the second run on, the stored data was already the editor's,
        // so it agreed with itself forever after.
        //
        // Nothing RENDERED differently either way: blocks are grouped by row
        // and slot first and only then ordered, and both numberings sort the
        // same within a column. That is why it only ever showed up as a
        // difference in a check and never as a wrong page.
        $position = 0;

        // ---- Row one: prose, with the reference material beside it.
        $row = $this->documents->insertRowGroup($id, 0);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::PROSE, [
            'title' => 'A prose block',
            'prose' => '<p>This page was created by <code>app:seed:catalogue --demo</code>. It '
                . 'exists so that the editing surface has a document to open and so that '
                . '<strong>every block type the editor offers</strong> appears at least once, '
                . 'which makes this page the working documentation for the block editor.</p>'
                . '<p>Open it at <code>/admin/edit</code> and the page you are reading is the '
                . 'page you are editing. There is no preview pane, because there is only one '
                . 'renderer.</p>',
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::IMAGE, [
            'image' => self::IMAGE_PID,
            'caption' => 'A picture block. This picture has no file, so the built-in placeholder is served.',
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::PULL_QUOTE, [
            'quote' => 'A pull quote is one sentence, set large, with somebody\'s name under it.',
            'quoteAttribution' => 'A pull quote block',
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::TABLE, [
            'title' => 'A table block',
            'headings' => ['Column one', 'Column two', 'Column three'],
            'rows' => [
                ['Row one', 'A value', 'Another value'],
                ['Row two', 'A value', 'Another value'],
                ['Row three', 'A value', 'Another value'],
            ],
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_SECONDARY, $position++, BlockTypes::LINKS, [
            'title' => 'A links block',
            'links' => [
                ['title' => 'A Programme', 'url' => '/programmes/b006q2x0'],
                ['title' => 'Series 1', 'url' => '/programmes/b0000sr1'],
                ['title' => 'A collection', 'url' => '/programmes/p03f6313'],
            ],
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_SECONDARY, $position++, BlockTypes::FAQ, [
            'title' => 'A questions block',
            'intro' => 'Each question opens on click, and the answers are prose.',
            'questions' => [
                [
                    'question' => 'What is this page?',
                    'answer' => '<p>An example feature, seeded by <code>--demo</code>.</p>',
                ],
                [
                    'question' => 'Can it be deleted?',
                    'answer' => '<p>Yes. Re-running the seed without <code>--demo</code> removes '
                        . 'it along with everything else.</p>',
                ],
                [
                    'question' => 'Where are the blocks defined?',
                    'answer' => '<p>In <code>App\\Admin\\Editorial\\BlockTypes</code>, which is '
                        . 'the one definition of a block\'s fields.</p>',
                ],
            ],
        ]);

        // ---- Row two: the blocks that point at catalogue rows.
        $row = $this->documents->insertRowGroup($id, 1);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::PROSE, [
            'title' => 'A second row',
            'prose' => '<p>A feature is a list of rows, and each row has a wide column and a '
                . 'narrow one. A block can be moved between the two, which is the whole of the '
                . 'layout an author controls.</p>'
                . '<ul><li>the wide column holds the reading matter;</li>'
                . '<li>the narrow one holds the things beside it;</li>'
                . '<li>and a profile has no rows at all, only a flat list.</li></ul>',
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_PRIMARY, $position++, BlockTypes::CLIPS, [
            'title' => 'A clips block',
            'clips' => [
                ['pid' => 'p0170bpd', 'caption' => 'A clip, chosen from the catalogue by pid'],
            ],
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_SECONDARY, $position++, BlockTypes::GALLERIES, [
            'title' => 'A galleries block',
            'galleries' => ['p019kj0y'],
        ]);
        $blocks += $this->block($id, $row, DocumentStore::SLOT_SECONDARY, $position++, BlockTypes::PROMOTIONS, [
            'title' => 'A promotions block',
            'layout' => 'grid',
            'promotions' => [
                [
                    'promotionTitle' => 'A featured item',
                    'url' => '/programmes/b0000sr1',
                    'shortSynopsis' => 'A headline, a picture, and somewhere it goes.',
                    'promotedItemId' => self::IMAGE_PID,
                ],
            ],
        ]);

        $this->documents->setState($id, DocumentStore::STATE_PUBLISHED);

        return $blocks;
    }

    // ================================================================
    // The profiles
    // ================================================================

    private function seedProfileGroup(): int
    {
        $id = $this->document(DocumentStore::TYPE_PROFILE, self::PROFILE_GROUP_ID, [
            'title' => 'Example Profiles',
            'profile_type' => 'group',
            'short_synopsis' => 'A group profile, with three individual profiles under it.',
            'long_synopsis' => 'A group profile is a page that lists the profiles beneath it. '
                . 'Each of the three below is a page of its own.',
            'tagline' => 'Three example profiles',
            'image_pid' => self::IMAGE_PID,
            'group_size' => 3,
            'position' => 0,
        ]);

        $this->block($id, null, DocumentStore::SLOT_PRIMARY, 0, BlockTypes::PROSE, [
            'prose' => '<p>Seeded by <code>app:seed:catalogue --demo</code>, so that the profile '
                . 'templates and the profile editing surface have something to render.</p>',
        ]);

        $this->documents->setState($id, DocumentStore::STATE_PUBLISHED);

        return $id;
    }

    /**
     * @param array<string, mixed> $person
     */
    private function seedPerson(int $groupId, array $person): int
    {
        $id = $this->document(DocumentStore::TYPE_PROFILE, $person['content_id'], [
            'title' => $person['title'],
            'profile_type' => 'individual',
            'short_synopsis' => $person['short'],
            'long_synopsis' => $person['long'],
            'tagline' => $person['tagline'],
            'image_pid' => self::IMAGE_PID,
            'parent_id' => $groupId,
            'position' => $person['position'],
        ]);

        $blocks = $this->block($id, null, DocumentStore::SLOT_PRIMARY, 0, BlockTypes::PROSE, [
            'title' => $person['heading'],
            'prose' => $person['prose'],
        ]);
        $blocks += $this->block($id, null, DocumentStore::SLOT_ONWARD, 1, BlockTypes::LINKS, [
            'title' => 'Next',
            'links' => [
                ['title' => 'Example Profiles', 'url' => '/programmes/b006q2x0/profiles'],
                ['title' => 'A Programme', 'url' => '/programmes/b006q2x0'],
            ],
        ]);

        // KEY FACTS: the key/value list at the top of an individual profile.
        // Seeded here so that the panel that edits them has something in it
        // on a freshly seeded site.
        $this->documents->replaceKeyFacts($id, $person['facts']);
        $this->documents->setState($id, DocumentStore::STATE_PUBLISHED);

        return $blocks;
    }

    /**
     * Three individual profiles, named for their position in the list.
     *
     * No person is described here, invented or otherwise. The three differ
     * only in how much is filled in, which is what a template has to cope
     * with: the third has no key facts at all, so that the empty case is
     * seeded too.
     *
     * @return array[]
     */
    private function people(): array
    {
        return [
            [
                'content_id' => self::PROFILE_ONE_ID,
                'title' => 'Profile One',
                'position' => 0,
                'short' => 'An individual profile, with key facts.',
                'long' => 'An individual profile page: a name, a description, a picture, a list '
                    . 'of key facts and a block of prose.',
                'tagline' => 'The first example profile',
                'heading' => 'A prose block',
                'prose' => '<p>An individual profile has no rows. Its blocks are a flat list, '
                    . 'and one of them can be marked as the onward-journey block, which renders '
                    . 'in the side column instead.</p>',
                'facts' => [
                    ['title' => 'A key fact', 'answer' => 'With a link', 'url' => '/programmes/b006q2x0'],
                    ['title' => 'Another key fact', 'answer' => 'Without one', 'url' => null],
                    ['title' => 'A third', 'answer' => 'Key facts are a key, a value and a position', 'url' => null],
                ],
            ],
            [
                'content_id' => self::PROFILE_TWO_ID,
                'title' => 'Profile Two',
                'position' => 1,
                'short' => 'A second individual profile, with one key fact.',
                'long' => 'The same shape as the first, with one key fact rather than three.',
                'tagline' => 'The second example profile',
                'heading' => 'A prose block',
                'prose' => '<p>Key facts are not blocks. They are their own small ordered list, '
                    . 'which is why they are edited in their own panel rather than in the '
                    . 'document.</p>',
                'facts' => [
                    ['title' => 'A key fact', 'answer' => 'On its own', 'url' => null],
                ],
            ],
            [
                'content_id' => self::PROFILE_THREE_ID,
                'title' => 'Profile Three',
                'position' => 2,
                'short' => 'A third individual profile, with no key facts.',
                'long' => 'Seeded with no key facts on purpose: a profile with none still has to '
                    . 'offer somewhere to add the first one.',
                'tagline' => 'The third example profile',
                'heading' => 'A prose block',
                'prose' => '<p>This profile has no key facts, so the key-facts table does not '
                    . 'render at all on the published page. The editing surface still offers a '
                    . 'place to add one, which is the point of marking the region on an element '
                    . 'that is always there.</p>',
                'facts' => [],
            ],
        ];
    }

    // ================================================================
    // Plumbing
    // ================================================================

    /**
     * Put the `project_space` option on the parent programme, if it has none.
     *
     * The option CASCADES TO DESCENDANTS, so setting it on the brand covers
     * its series, episodes, clips, galleries and collection - and it is only
     * the programme a page hangs off that the Show controllers check.
     */
    private function syncProjectSpace(): void
    {
        $repository = $this->entityManager->getRepository(CoreEntity::class);
        /** @var CoreEntity|null $programme */
        $programme = $repository->findOneBy(['pid' => self::PARENT_PID]);
        if ($programme === null) {
            throw new RuntimeException(sprintf(
                'The example pages hang off %s, which is not in the catalogue. Seed the '
                . 'catalogue first, or pass --no-pages.',
                self::PARENT_PID
            ));
        }

        $options = $programme->getOptions();
        $options = is_array($options) ? $options : [];
        if (($options['project_space'] ?? '') !== self::PROJECT_SPACE) {
            $options['project_space'] = self::PROJECT_SPACE;
            $programme->setOptions($options);
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function document(string $type, string $contentId, array $values): int
    {
        return $this->documents->insertDocument([
            'type' => $type,
            'content_id' => $contentId,
            'file_id' => $type . '-' . $contentId,
            'parent_pid' => self::PARENT_PID,
            'project_space' => self::PROJECT_SPACE,
            'branding_id' => '',
        ] + $values);
    }

    /**
     * @param array<string, mixed> $fields
     * @return int always 1, so callers can sum
     */
    private function block(int $documentId, ?int $rowGroupId, string $slot, int $position, string $type, array $fields): int
    {
        $this->documents->insertBlock(
            $documentId,
            $rowGroupId,
            $slot,
            $position,
            $type,
            // The same normalisation Admin applies on every save. See the
            // class docblock for why the seed does not hand-write the JSON.
            $this->payload->normalise($type, $fields)
        );

        return 1;
    }
}
