<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use App\Controller\Helpers\IsiteKeyHelper;
use App\ExternalApi\Isite\Domain\Article;
use App\ExternalApi\Isite\Domain\ContentBlock\AbstractContentBlock;
use App\ExternalApi\Isite\Domain\KeyFact;
use App\ExternalApi\Isite\Domain\Profile;
use App\ExternalApi\Isite\Domain\RowGroup;
use Psr\Log\LoggerInterface;

/**
 * Stored document rows -> Article and Profile domain objects.
 *
 * The replacement for App\ExternalApi\Isite\Mapper\{Article,Profile,RowGroup,
 * KeyFact}Mapper, which built the same objects out of XML. Nothing downstream
 * knows the difference: the four controllers, every presenter and every
 * template are untouched, because the objects they receive are the same
 * objects.
 *
 * Three decisions worth knowing about:
 *
 * THE PUBLIC KEY IS DERIVED, NOT STORED. The `{key}` in
 * /programmes/articles/{key}/{slug} is the document's GUID written in another
 * base (App\Controller\Helpers\IsiteKeyHelper), and the Show controllers
 * convert the key back to a GUID to do the lookup. Storing the key as well
 * would be storing the same fact twice, and the failure mode of the two
 * disagreeing is a page that redirects to itself forever.
 *
 * PARENTS ARE THE IMMEDIATE PARENT ONLY, and only for profiles. The Profile
 * Show controller asks for `getParents()` and then fetches THEIR children to
 * build the sibling list, so putting a grandparent in that array would list
 * the document's aunts beside it. Articles have no hierarchy here at all -
 * they hang off a programme - so their `parents` is always empty, which also
 * avoids BaseIsiteObject::getParent()'s `?Profile` return type, a type an
 * Article parent could never satisfy.
 *
 * A PARENT IS BUILT SHALLOW: no blocks, no key facts, no parent of its own.
 * It exists to be a title, a link and something to hang siblings off, and
 * building it deep would read the whole ancestry's content on every page.
 */
class DocumentFactory
{
    /** @var IsiteKeyHelper */
    private $keyHelper;

    /** @var BlockFactory */
    private $blockFactory;

    /** @var DocumentStore */
    private $store;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        IsiteKeyHelper $keyHelper,
        BlockFactory $blockFactory,
        DocumentStore $store,
        LoggerInterface $logger
    ) {
        $this->keyHelper = $keyHelper;
        $this->blockFactory = $blockFactory;
        $this->store = $store;
        $this->logger = $logger;
    }

    /**
     * A document with everything on it: blocks, rows, key facts, parent.
     *
     * @param array<string, mixed> $row
     * @return Article|Profile
     */
    public function full(array $row, bool $includeDrafts)
    {
        $id = (int) $row['id'];
        $blockRows = $this->store->blocksOf($id);
        $blocks = $this->blockFactory->buildAll($blockRows);

        $parents = [];
        if ($row['type'] === DocumentStore::TYPE_PROFILE && $row['parent_id'] !== null) {
            $parentRow = $this->store->find((int) $row['parent_id']);
            if ($parentRow !== null
                && ($includeDrafts || $parentRow['state'] === DocumentStore::STATE_PUBLISHED)
            ) {
                $parents[] = $this->shallowProfile($parentRow);
            }
        }

        if ($row['type'] === DocumentStore::TYPE_ARTICLE) {
            return $this->article($row, $this->rowGroups($id, $blockRows, $blocks), $parents);
        }

        return $this->profile(
            $row,
            $this->flatBlocks($blockRows, $blocks, DocumentStore::SLOT_PRIMARY),
            $this->onwardBlock($blockRows, $blocks),
            $this->keyFacts($id),
            $parents
        );
    }

    /**
     * A document for a LISTING: no blocks, no key facts, no parent.
     *
     * The index pages and the sibling/child lists render a title, an image
     * and a synopsis, and nothing else. Reading every block of every one of
     * 48 documents to render 48 links is the kind of thing that makes a
     * listing page time out.
     *
     * @param array<string, mixed> $row
     * @return Article|Profile
     */
    public function summary(array $row)
    {
        if ($row['type'] === DocumentStore::TYPE_ARTICLE) {
            return $this->article($row, [], []);
        }

        return $this->shallowProfile($row);
    }

    // ===================================================================

    /**
     * @param array<string, mixed> $row
     * @param RowGroup[] $rowGroups
     * @param array $parents
     */
    private function article(array $row, array $rowGroups, array $parents): Article
    {
        $article = new Article(
            (string) $row['title'],
            $this->key($row),
            (string) $row['file_id'],
            (string) $row['project_space'],
            (string) ($row['parent_pid'] ?? ''),
            $this->nullableString($row['short_synopsis'] ?? null),
            (string) $row['branding_id'],
            (string) $row['image_pid'],
            $parents,
            $rowGroups,
            $this->nullableString($row['site_key'] ?? null)
        );

        // An article has no children in this model, and getChildren() throws
        // DataNotFetchedException until something sets them. The listing
        // templates ask, so answer once here rather than making every caller
        // remember.
        $article->setChildren([]);
        $article->setChildCount(0);

        return $article;
    }

    /**
     * @param array<string, mixed> $row
     * @param AbstractContentBlock[] $contentBlocks
     * @param KeyFact[] $keyFacts
     * @param array $parents
     */
    private function profile(
        array $row,
        array $contentBlocks,
        ?AbstractContentBlock $onwardBlock,
        array $keyFacts,
        array $parents
    ): Profile {
        return new Profile(
            $this->logger,
            (string) $row['title'],
            $this->key($row),
            (string) $row['file_id'],
            $this->profileType($row),
            (string) $row['project_space'],
            (string) ($row['parent_pid'] ?? ''),
            $this->nullableString($row['short_synopsis'] ?? null),
            (string) ($row['long_synopsis'] ?? ''),
            (string) $row['branding_id'],
            $contentBlocks,
            $keyFacts,
            (string) $row['image_pid'],
            $this->nullableString($row['portrait_image_pid'] ?? null),
            $onwardBlock,
            $this->nullableString($row['tagline'] ?? null),
            $parents,
            $this->nullableString($row['site_key'] ?? null),
            $row['group_size'] === null ? null : (int) $row['group_size']
        );
    }

    /** @param array<string, mixed> $row */
    private function shallowProfile(array $row): Profile
    {
        return $this->profile($row, [], null, [], []);
    }

    /**
     * An article's rows, each with its two columns of blocks.
     *
     * @param array[] $blockRows
     * @param array<int, AbstractContentBlock> $blocks
     * @return RowGroup[]
     */
    private function rowGroups(int $documentId, array $blockRows, array $blocks): array
    {
        $byRowGroup = [];
        foreach ($blockRows as $blockRow) {
            $rowGroupId = $blockRow['row_group_id'] === null ? 0 : (int) $blockRow['row_group_id'];
            $slot = (string) $blockRow['slot'];
            $block = $blocks[(int) $blockRow['id']] ?? null;
            if ($block === null || $slot === DocumentStore::SLOT_ONWARD) {
                continue;
            }
            $byRowGroup[$rowGroupId][$slot][] = $block;
        }

        $rowGroups = [];
        foreach ($this->store->rowGroupsOf($documentId) as $rowGroupRow) {
            $id = (int) $rowGroupRow['id'];
            $primary = $byRowGroup[$id][DocumentStore::SLOT_PRIMARY] ?? [];
            $secondary = $byRowGroup[$id][DocumentStore::SLOT_SECONDARY] ?? [];
            if (!$primary && !$secondary) {
                // An empty row renders an empty two-column grid.
                continue;
            }
            $rowGroups[] = new RowGroup($primary, $secondary);
        }

        // Blocks whose row was deleted, or that were written without one, are
        // not silently lost: they become one more row at the end. Losing an
        // editor's block because of a referential accident is worse than
        // showing it in the wrong place, where they can see it and move it.
        $orphans = $byRowGroup[0][DocumentStore::SLOT_PRIMARY] ?? [];
        $orphanSecondary = $byRowGroup[0][DocumentStore::SLOT_SECONDARY] ?? [];
        if ($orphans || $orphanSecondary) {
            $rowGroups[] = new RowGroup($orphans, $orphanSecondary);
        }

        return $rowGroups;
    }

    /**
     * A profile's flat block list.
     *
     * @param array[] $blockRows
     * @param array<int, AbstractContentBlock> $blocks
     * @return AbstractContentBlock[]
     */
    private function flatBlocks(array $blockRows, array $blocks, string $slot): array
    {
        $flat = [];
        foreach ($blockRows as $blockRow) {
            if ((string) $blockRow['slot'] !== $slot) {
                continue;
            }
            $block = $blocks[(int) $blockRow['id']] ?? null;
            if ($block !== null) {
                $flat[] = $block;
            }
        }

        return $flat;
    }

    /**
     * @param array[] $blockRows
     * @param array<int, AbstractContentBlock> $blocks
     */
    private function onwardBlock(array $blockRows, array $blocks): ?AbstractContentBlock
    {
        $onward = $this->flatBlocks($blockRows, $blocks, DocumentStore::SLOT_ONWARD);

        return $onward ? reset($onward) : null;
    }

    /** @return KeyFact[] */
    private function keyFacts(int $documentId): array
    {
        $facts = [];
        foreach ($this->store->keyFactsOf($documentId) as $row) {
            $url = $this->nullableString($row['url'] ?? null);
            $facts[] = new KeyFact((string) $row['title'], (string) $row['answer'], $url);
        }

        return $facts;
    }

    /** @param array<string, mixed> $row */
    private function key(array $row): string
    {
        return $this->keyHelper->convertGuidToKey((string) $row['content_id']);
    }

    /**
     * `individual` or `group`, and never anything else: Profile::isIndividual()
     * and isGroup() are a closed pair, and a third value would make a profile
     * neither, which renders a page with no body and no list.
     *
     * @param array<string, mixed> $row
     */
    private function profileType(array $row): string
    {
        return ((string) ($row['profile_type'] ?? '')) === 'group' ? 'group' : 'individual';
    }

    /** @param mixed $value */
    private function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $string = (string) $value;

        return $string === '' ? null : $string;
    }
}
