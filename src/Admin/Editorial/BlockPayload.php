<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use InvalidArgumentException;

/**
 * Normalising and sanitising a block's fields on the way into the database.
 *
 * ONE gate for both editors. The hand-written form screens and the JSON API
 * the React editor talks to both come through here, so there is a single
 * answer to "what is allowed in a block" and a single place that calls the
 * sanitiser. An endpoint that stored a payload directly would be a
 * stored-XSS hole regardless of how careful the other one was.
 *
 * Three rules, applied per field:
 *
 *   RICH TEXT   runs through App\Admin\Editorial\HtmlSanitiser::sanitise().
 *               Only the prose body and an FAQ answer are rich text, because
 *               those are the only two fields the public templates render
 *               with `|raw`.
 *   PLAIN TEXT  everything else: tags removed, entities resolved, whitespace
 *               collapsed. The templates escape these, so markup in them
 *               would only ever be displayed as literal angle brackets.
 *   PIDS        validated against the pid format and dropped if they are not
 *               pids. A malformed pid cannot have a URL generated for it, so
 *               it would throw on the page rather than at the save.
 *
 * The normalised payload is also what comes BACK out to the editor, which is
 * what makes the round trip exact: the editor is shown the stored version,
 * not its own submission.
 */
class BlockPayload
{
    /** @var HtmlSanitiser */
    private $sanitiser;

    public function __construct(HtmlSanitiser $sanitiser)
    {
        $this->sanitiser = $sanitiser;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InvalidArgumentException when the type is not one an editor can place
     */
    public function normalise(string $type, array $input): array
    {
        if (!BlockTypes::exists($type)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a block type.', $type));
        }

        switch ($type) {
            case BlockTypes::PROSE:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'prose' => $this->sanitiser->sanitise((string) ($input['prose'] ?? '')),
                    'image' => $this->pid($input['image'] ?? ''),
                    'imageCaption' => $this->text($input['imageCaption'] ?? '', 255),
                    'quote' => $this->text($input['quote'] ?? '', 1000),
                    'quoteAttribution' => $this->text($input['quoteAttribution'] ?? '', 255),
                    'clip' => $this->pid($input['clip'] ?? ''),
                    // The template uses this as a CSS class suffix
                    // (`pull--{{ mediaPosition }}-spaced@bpw`), so it is a
                    // closed set, not free text.
                    'mediaPosition' => in_array($input['mediaPosition'] ?? '', ['left', 'right'], true)
                        ? (string) $input['mediaPosition']
                        : 'right',
                ];

            case BlockTypes::PULL_QUOTE:
                // A block of its own, stored in its own row, and rendered by
                // the SAME presenter: App\Admin\Editorial\BlockFactory
                // builds the vendor Prose domain object with nothing in it but
                // these two fields, because the vendor model has no standalone
                // quote type and is not ours to change. The block_type column
                // is this application's own, so the editor's idea of "a pull
                // quote is one block" and the domain model's idea of "a quote
                // is a field of Prose" meet here and nowhere else.
                return [
                    'quote' => $this->text($input['quote'] ?? '', 1000),
                    'quoteAttribution' => $this->text($input['quoteAttribution'] ?? '', 255),
                ];

            case BlockTypes::IMAGE:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'image' => $this->pid($input['image'] ?? ''),
                    'caption' => $this->text($input['caption'] ?? '', 255),
                ];

            case BlockTypes::LINKS:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'links' => $this->links($input['links'] ?? []),
                ];

            case BlockTypes::FAQ:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'intro' => $this->text($input['intro'] ?? '', 2000),
                    'questions' => $this->questions($input['questions'] ?? []),
                ];

            case BlockTypes::TABLE:
                return $this->table($input);

            case BlockTypes::PROMOTIONS:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'layout' => ($input['layout'] ?? '') === 'grid' ? 'grid' : 'list',
                    'promotions' => $this->promotions($input['promotions'] ?? []),
                ];

            case BlockTypes::GALLERIES:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'galleries' => $this->pidList($input['galleries'] ?? []),
                ];

            case BlockTypes::CLIPS:
                return [
                    'title' => $this->text($input['title'] ?? '', 255),
                    'clips' => $this->clips($input['clips'] ?? []),
                ];
        }

        // Unreachable: BlockTypes::exists() has already been checked.
        return [];
    }

    /**
     * A one-line summary of a block, for a list of them. Written to be the
     * thing an editor recognises their own block by.
     *
     * @param array<string, mixed> $payload
     */
    public function summarise(string $type, array $payload): string
    {
        switch ($type) {
            case BlockTypes::PROSE:
                $words = $this->sanitiser->plainText((string) ($payload['prose'] ?? ''));
                $extras = [];
                if (($payload['image'] ?? '') !== '') {
                    $extras[] = 'picture';
                }
                if (($payload['clip'] ?? '') !== '') {
                    $extras[] = 'clip';
                }
                if (($payload['quote'] ?? '') !== '') {
                    $extras[] = 'quote';
                }
                $summary = $this->truncate($words, 120);
                if ($extras) {
                    $summary .= ($summary === '' ? '' : ' ') . '[' . implode(', ', $extras) . ']';
                }

                return $summary;
            case BlockTypes::PULL_QUOTE:
                return $this->truncate((string) ($payload['quote'] ?? ''), 120);
            case BlockTypes::IMAGE:
                return trim((string) ($payload['caption'] ?? '')) ?: (string) ($payload['image'] ?? '');
            case BlockTypes::LINKS:
                return $this->countLabel(count((array) ($payload['links'] ?? [])), 'link');
            case BlockTypes::FAQ:
                return $this->countLabel(count((array) ($payload['questions'] ?? [])), 'question');
            case BlockTypes::TABLE:
                return $this->countLabel(count((array) ($payload['rows'] ?? [])), 'row');
            case BlockTypes::PROMOTIONS:
                return $this->countLabel(count((array) ($payload['promotions'] ?? [])), 'promotion')
                    . ', ' . (string) ($payload['layout'] ?? 'list');
            case BlockTypes::GALLERIES:
                return implode(', ', (array) ($payload['galleries'] ?? []));
            case BlockTypes::CLIPS:
                $pids = [];
                foreach ((array) ($payload['clips'] ?? []) as $clip) {
                    $pids[] = (string) ($clip['pid'] ?? '');
                }

                return implode(', ', array_filter($pids));
        }

        return '';
    }

    // ===================================================================

    /** @param mixed $value */
    private function text($value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $text = $this->sanitiser->plainText((string) $value);

        return mb_substr($text, 0, $maxLength);
    }

    /**
     * A pid, or '' - never a half-valid one.
     *
     * The requirement is at least eight lower-case alphanumerics with no
     * vowels (App\Admin\Pid\PidGenerator::PATTERN). The vendor Pid value
     * object enforces it and throws, and a pid that gets past a save cannot
     * have a URL generated for it at all - so the failure would appear on
     * every page about the thing rather than here.
     *
     * @param mixed $value
     */
    private function pid($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $candidate = strtolower(trim((string) $value));
        if ($candidate === '') {
            return '';
        }

        try {
            return (string) new Pid($candidate);
        } catch (InvalidArgumentException $e) {
            return '';
        }
    }

    /**
     * @param mixed $values
     * @return string[]
     */
    private function pidList($values): array
    {
        if (is_string($values)) {
            $values = preg_split('/[\s,]+/', $values) ?: [];
        }
        if (!is_array($values)) {
            return [];
        }

        $pids = [];
        foreach ($values as $value) {
            $pid = $this->pid(is_array($value) ? ($value['pid'] ?? '') : $value);
            if ($pid !== '' && !in_array($pid, $pids, true)) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }

    /**
     * @param mixed $values
     * @return array[] each: ['title' => string, 'url' => string]
     */
    private function links($values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $links = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            $title = $this->text($value['title'] ?? '', 255);
            $url = $this->sanitiser->safeUrl((string) ($value['url'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $links[] = ['title' => $title, 'url' => $url];
        }

        return $links;
    }

    /**
     * @param mixed $values
     * @return array[] each: ['question' => string, 'answer' => string]
     */
    private function questions($values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $questions = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            $question = $this->text($value['question'] ?? '', 500);
            // The answer IS rendered with |raw (faq.html.twig), so it is rich
            // text and goes through the sanitiser.
            $answer = $this->sanitiser->sanitise((string) ($value['answer'] ?? ''));
            if ($question === '' && $answer === '') {
                continue;
            }
            $questions[] = ['question' => $question, 'answer' => $answer];
        }

        return $questions;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function table(array $input): array
    {
        $headings = [];
        foreach ((array) ($input['headings'] ?? []) as $heading) {
            $headings[] = $this->text($heading, 255);
        }
        $headings = array_slice($headings, 0, 3);

        $rows = [];
        foreach ((array) ($input['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach (array_slice($row, 0, max(1, count($headings))) as $cell) {
                $cells[] = $this->text($cell, 500);
            }
            // A row of nothing is a row an editor deleted the contents of.
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = $cells;
        }

        return [
            // Table's constructor takes a non-nullable string title, unlike
            // every other block.
            'title' => $this->text($input['title'] ?? '', 255),
            'headings' => $headings,
            'rows' => $rows,
        ];
    }

    /**
     * @param mixed $values
     * @return array[]
     */
    private function promotions($values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $promotions = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            $title = $this->text($value['promotionTitle'] ?? '', 255);
            $url = $this->sanitiser->safeUrl((string) ($value['url'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $promotions[] = [
                'promotionTitle' => $title,
                'url' => $url,
                // The template passes this to the image helper, so it is an
                // image pid rather than an arbitrary id.
                'promotedItemId' => $this->pid($value['promotedItemId'] ?? ''),
                'shortSynopsis' => $this->text($value['shortSynopsis'] ?? '', 500),
            ];
        }

        return $promotions;
    }

    /**
     * @param mixed $values
     * @return array[] each: ['pid' => string, 'caption' => string]
     */
    private function clips($values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $clips = [];
        foreach ($values as $value) {
            $pid = $this->pid(is_array($value) ? ($value['pid'] ?? '') : $value);
            if ($pid === '') {
                continue;
            }
            $clips[] = [
                'pid' => $pid,
                'caption' => $this->text(is_array($value) ? ($value['caption'] ?? '') : '', 500),
            ];
        }

        return $clips;
    }

    private function countLabel(int $count, string $noun): string
    {
        return $count . ' ' . $noun . ($count === 1 ? '' : 's');
    }

    private function truncate(string $text, int $length): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $length - 1)) . '…';
    }
}
