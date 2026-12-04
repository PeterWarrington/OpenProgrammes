<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use App\ExternalApi\Isite\Domain\ContentBlock\AbstractContentBlock;
use App\ExternalApi\Isite\Domain\ContentBlock\ClipBlock\ClipStandAlone;
use App\ExternalApi\Isite\Domain\ContentBlock\ClipBlock\ClipStream;
use App\ExternalApi\Isite\Domain\ContentBlock\ClipBlock\StreamItem;
use App\ExternalApi\Isite\Domain\ContentBlock\Faq;
use App\ExternalApi\Isite\Domain\ContentBlock\Galleries;
use App\ExternalApi\Isite\Domain\ContentBlock\Image;
use App\ExternalApi\Isite\Domain\ContentBlock\Links;
use App\ExternalApi\Isite\Domain\ContentBlock\Promotions;
use App\ExternalApi\Isite\Domain\ContentBlock\Prose;
use App\ExternalApi\Isite\Domain\ContentBlock\Table;
use BBC\ProgrammesPagesService\Domain\Entity\Clip;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\VersionsService;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Stored block rows -> content-block domain objects.
 *
 * The direct replacement for App\ExternalApi\Isite\Mapper\ContentBlockMapper,
 * which did the same job from XML, and it is worth reading that class
 * alongside this one: the field names, the single-versus-carousel clip rule
 * and the "drop a block whose referenced entities have all gone" behaviour are
 * all transcribed from it rather than reinvented, because the presenters and
 * templates downstream were built against those decisions.
 *
 * ===================== THE TRAP THIS CLASS EXISTS FOR =====================
 *
 * Content blocks EMBED REAL PROGRAMME ENTITIES. `Prose` takes a
 * `BBC\...\Domain\Entity\Clip` and a `Version`; `Galleries` takes Gallery
 * entities; `ClipStandAlone` takes a Clip and the streamable Version that
 * makes it playable. Those are pages-service domain objects, immutable and
 * built by a mapper from a cached query - they cannot be serialised into a
 * block payload and they must not be.
 *
 * So a payload stores the PID and the entity is fetched here, at read time.
 * Which means a document with ten clip blocks could be ten queries, and
 * `buildAll()` exists to stop that: it sweeps every block of the document
 * first, collects every pid, and fetches the clips, the galleries and the
 * streamable versions in one query each. Call `buildAll()`, never `build()`
 * in a loop.
 *
 * ===================== AND WHAT IT RE-SANITISES ===========================
 *
 * Rich text goes through the sanitiser again on the way OUT. Admin sanitises
 * on the way in, so this is belt and braces - but the braces are the point:
 * a row written by an import, a migration or a hand-run UPDATE has not been
 * through Admin, and the only thing between a block payload and `|raw` in a
 * template is this class.
 */
class BlockFactory
{
    /** @var CoreEntitiesService */
    private $coreEntitiesService;

    /** @var VersionsService */
    private $versionsService;

    /** @var HtmlSanitiser */
    private $sanitiser;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        CoreEntitiesService $coreEntitiesService,
        VersionsService $versionsService,
        HtmlSanitiser $sanitiser,
        LoggerInterface $logger
    ) {
        $this->coreEntitiesService = $coreEntitiesService;
        $this->versionsService = $versionsService;
        $this->sanitiser = $sanitiser;
        $this->logger = $logger;
    }

    /**
     * Build every block of a document, with the entities they reference
     * fetched in bulk first.
     *
     * Blocks that come out null - an unsupported type, or a clip block whose
     * every clip has been deleted - are dropped, which is what the XML mapper
     * did and what the templates expect.
     *
     * @param array[] $rows rows from DocumentStore::blocksOf()
     * @return array<int, AbstractContentBlock> keyed by block row id
     */
    public function buildAll(array $rows): array
    {
        $payloads = [];
        foreach ($rows as $row) {
            $payloads[(int) $row['id']] = DocumentStore::decode($row['payload'] ?? null);
        }

        $context = $this->preload($rows, $payloads);

        $blocks = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $block = $this->build((string) $row['block_type'], $payloads[$id], $context);
            if ($block !== null) {
                $blocks[$id] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array $context from preload(): clips, versions and galleries, each
     *        keyed by pid
     */
    public function build(string $type, array $payload, array $context): ?AbstractContentBlock
    {
        switch ($type) {
            case BlockTypes::PROSE:
                return $this->prose($payload, $context);
            case BlockTypes::PULL_QUOTE:
                return $this->pullQuote($payload);
            case BlockTypes::IMAGE:
                return $this->image($payload);
            case BlockTypes::LINKS:
                return $this->links($payload);
            case BlockTypes::FAQ:
                return $this->faq($payload);
            case BlockTypes::TABLE:
                return $this->table($payload);
            case BlockTypes::PROMOTIONS:
                return $this->promotions($payload);
            case BlockTypes::GALLERIES:
                return $this->galleries($payload, $context);
            case BlockTypes::CLIPS:
                return $this->clips($payload, $context);
        }

        $this->logger->warning(sprintf(
            'Editorial block type "%s" is stored but is not one Admin can build; the block was '
            . 'left off the page. See App\Admin\Editorial\BlockTypes.',
            $type
        ));

        return null;
    }

    /**
     * Fetch every programme entity the given blocks refer to, in one query
     * per kind.
     *
     * @param array[] $rows
     * @param array<int, array<string, mixed>> $payloads
     * @return array clips, versions and galleries, each keyed by pid
     */
    public function preload(array $rows, array $payloads): array
    {
        $clipPids = [];
        $galleryPids = [];

        foreach ($rows as $row) {
            $payload = $payloads[(int) $row['id']] ?? [];
            switch ((string) $row['block_type']) {
                case BlockTypes::PROSE:
                    $pid = $this->pid($payload['clip'] ?? '');
                    if ($pid !== null) {
                        $clipPids[(string) $pid] = $pid;
                    }
                    break;
                case BlockTypes::CLIPS:
                    foreach ((array) ($payload['clips'] ?? []) as $clip) {
                        $pid = $this->pid(is_array($clip) ? ($clip['pid'] ?? '') : $clip);
                        if ($pid !== null) {
                            $clipPids[(string) $pid] = $pid;
                        }
                    }
                    break;
                case BlockTypes::GALLERIES:
                    foreach ((array) ($payload['galleries'] ?? []) as $gallery) {
                        $pid = $this->pid(is_array($gallery) ? ($gallery['pid'] ?? '') : $gallery);
                        if ($pid !== null) {
                            $galleryPids[(string) $pid] = $pid;
                        }
                    }
                    break;
            }
        }

        $clips = [];
        $versions = [];
        $galleries = [];

        if ($clipPids) {
            $clips = $this->coreEntitiesService->findByPids(array_values($clipPids), 'Clip');
            // Keyed by clip pid, which is how the streamable-version lookup
            // returns them and how the blocks look them up.
            $versions = $this->versionsService->findStreamableVersionForProgrammeItems($clips);
        }
        if ($galleryPids) {
            $galleries = $this->coreEntitiesService->findByPids(array_values($galleryPids), 'Gallery');
        }

        return ['clips' => $clips, 'versions' => $versions, 'galleries' => $galleries];
    }

    /** An empty preload context, for building a single block in isolation. */
    public static function emptyContext(): array
    {
        return ['clips' => [], 'versions' => [], 'galleries' => []];
    }

    // ===================================================================

    /**
     * @param array<string, mixed> $payload
     * @param array $context from preload(): clips, versions and galleries, each
     *        keyed by pid
     */
    private function prose(array $payload, array $context): Prose
    {
        $clipPid = (string) ($payload['clip'] ?? '');

        return new Prose(
            $this->nullableString($payload['title'] ?? null),
            $this->sanitiser->sanitise((string) ($payload['prose'] ?? '')),
            $this->nullableString($payload['image'] ?? null),
            $this->nullableString($payload['imageCaption'] ?? null),
            $this->nullableString($payload['quote'] ?? null),
            $this->nullableString($payload['quoteAttribution'] ?? null),
            $context['clips'][$clipPid] ?? null,
            // Not nullable in the constructor, and used as a CSS class
            // suffix, so it always has a value.
            in_array($payload['mediaPosition'] ?? '', ['left', 'right'], true)
                ? (string) $payload['mediaPosition']
                : 'right',
            $context['versions'][$clipPid] ?? null
        );
    }

    /**
     * A standalone pull quote, built as the vendor Prose object with nothing
     * in it but the quote.
     *
     * ===================== WHY THERE IS NO QUOTE DOMAIN CLASS =============
     *
     * Because the vendor model has no standalone quote type: a quote exists
     * only as two fields of `Prose`. Those classes are not ours to change, and
     * the presenter that renders a quote
     * (@Ds2013/.../ContentBlock/Prose/prose.html.twig) already renders it
     * perfectly well from a Prose with an empty body - a
     * `blockquote.full-quote` with the quote, the icon and the citation, and
     * no paragraphs around it.
     *
     * So the editor's `pullQuote` is a storage type, in this application's own
     * `admin_document_block.block_type` column, that maps onto the vendor
     * model's existing shape. Nothing downstream knows or needs to.
     *
     * `mediaPosition` is 'right' because the constructor does not accept null,
     * and with no paragraphs beside it there is nothing for the float to sit
     * against - so it has no visible effect here. That is the one appearance
     * difference between a quote carried by a text block and a quote of its
     * own, and it is documented on BlockTypes::SPLIT_WARNING.
     *
     * @param array<string, mixed> $payload
     */
    private function pullQuote(array $payload): ?Prose
    {
        $quote = $this->nullableString($payload['quote'] ?? null);
        if ($quote === null) {
            // A pull quote with no words renders an empty blockquote with a
            // quotation mark in it, which is worse than nothing.
            return null;
        }

        return new Prose(
            null,
            '',
            null,
            null,
            $quote,
            $this->nullableString($payload['quoteAttribution'] ?? null),
            null,
            'right',
            null
        );
    }

    /** @param array<string, mixed> $payload */
    private function image(array $payload): ?Image
    {
        $pid = (string) ($payload['image'] ?? '');
        if ($pid === '') {
            // A picture block with no picture renders an <img> with no source.
            return null;
        }

        return new Image(
            $pid,
            $this->nullableString($payload['title'] ?? null),
            $this->nullableString($payload['caption'] ?? null)
        );
    }

    /** @param array<string, mixed> $payload */
    private function links(array $payload): ?Links
    {
        // The domain object is a title => url map, which is what the template
        // iterates, so two links with the same title collapse into one. That
        // is upstream's shape and the template depends on it.
        $links = [];
        foreach ((array) ($payload['links'] ?? []) as $link) {
            if (!is_array($link)) {
                continue;
            }
            $title = (string) ($link['title'] ?? '');
            $url = $this->sanitiser->safeUrl((string) ($link['url'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $links[$title] = $url;
        }

        if (!$links) {
            return null;
        }

        return new Links($this->nullableString($payload['title'] ?? null), $links);
    }

    /** @param array<string, mixed> $payload */
    private function faq(array $payload): ?Faq
    {
        $questions = [];
        foreach ((array) ($payload['questions'] ?? []) as $question) {
            if (!is_array($question)) {
                continue;
            }
            $questions[] = [
                'question' => (string) ($question['question'] ?? ''),
                // Rendered with |raw by faq.html.twig.
                'answer' => $this->sanitiser->sanitise((string) ($question['answer'] ?? '')),
            ];
        }

        $intro = (string) ($payload['intro'] ?? '');
        if (!$questions && $intro === '') {
            return null;
        }

        return new Faq($this->nullableString($payload['title'] ?? null), $intro, $questions);
    }

    /** @param array<string, mixed> $payload */
    private function table(array $payload): ?Table
    {
        $headings = [];
        foreach ((array) ($payload['headings'] ?? []) as $heading) {
            $headings[] = (string) $heading;
        }

        $rows = [];
        foreach ((array) ($payload['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($row as $cell) {
                $cells[] = (string) $cell;
            }
            $rows[] = $cells;
        }

        if (!$rows) {
            return null;
        }

        return new Table((string) ($payload['title'] ?? ''), $headings, $rows);
    }

    /** @param array<string, mixed> $payload */
    private function promotions(array $payload): ?Promotions
    {
        $promotions = [];
        foreach ((array) ($payload['promotions'] ?? []) as $promotion) {
            if (!is_array($promotion)) {
                continue;
            }
            $url = $this->sanitiser->safeUrl((string) ($promotion['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $promotions[] = [
                'promotionTitle' => (string) ($promotion['promotionTitle'] ?? ''),
                'url' => $url,
                'promotedItemId' => (string) ($promotion['promotedItemId'] ?? ''),
                'shortSynopsis' => (string) ($promotion['shortSynopsis'] ?? ''),
            ];
        }

        if (!$promotions) {
            return null;
        }

        return new Promotions(
            $promotions,
            ($payload['layout'] ?? '') === 'grid' ? 'grid' : 'list',
            $this->nullableString($payload['title'] ?? null)
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array $context from preload(): clips, versions and galleries, each
     *        keyed by pid
     */
    private function galleries(array $payload, array $context): ?Galleries
    {
        $galleries = [];
        foreach ((array) ($payload['galleries'] ?? []) as $entry) {
            $pid = (string) (is_array($entry) ? ($entry['pid'] ?? '') : $entry);
            if (isset($context['galleries'][$pid])) {
                $galleries[] = $context['galleries'][$pid];
            }
        }

        // A galleries block whose galleries have all been deleted renders an
        // empty panel with a "0 galleries" heading, so it is dropped - which
        // is exactly what the XML mapper did.
        if (!$galleries) {
            return null;
        }

        return new Galleries($this->nullableString($payload['title'] ?? null), $galleries);
    }

    /**
     * One clip gets a player; several get a carousel.
     *
     * The rule is counted over the clips that actually EXIST, not over the
     * pids in the payload, so a carousel of three whose middle clip was
     * deleted becomes a carousel of two and a carousel of one becomes a
     * player.
     *
     * @param array<string, mixed> $payload
     * @param array $context from preload(): clips, versions and galleries, each
     *        keyed by pid
     */
    private function clips(array $payload, array $context): ?AbstractContentBlock
    {
        $found = [];
        foreach ((array) ($payload['clips'] ?? []) as $entry) {
            $pid = (string) (is_array($entry) ? ($entry['pid'] ?? '') : $entry);
            $clip = $context['clips'][$pid] ?? null;
            if ($clip instanceof Clip) {
                $found[] = [
                    'pid' => $pid,
                    'clip' => $clip,
                    'caption' => (string) (is_array($entry) ? ($entry['caption'] ?? '') : ''),
                ];
            }
        }

        if (!$found) {
            return null;
        }

        $title = (string) ($payload['title'] ?? '');

        if (count($found) === 1) {
            return new ClipStandAlone(
                $title,
                $found[0]['caption'],
                $found[0]['clip'],
                $context['versions'][$found[0]['pid']] ?? null
            );
        }

        $items = [];
        foreach ($found as $entry) {
            $items[] = new StreamItem($entry['caption'], $entry['clip']);
        }

        return new ClipStream($title, $items);
    }

    /** @param mixed $value */
    private function nullableString($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $string = (string) $value;

        return $string === '' ? null : $string;
    }

    /** @param mixed $value */
    private function pid($value): ?Pid
    {
        if (!is_scalar($value) || (string) $value === '') {
            return null;
        }

        try {
            return new Pid((string) $value);
        } catch (InvalidArgumentException $e) {
            $this->logger->error(sprintf(
                'Editorial block holds "%s", which is not a pid; the reference was ignored.',
                (string) $value
            ));

            return null;
        }
    }
}
