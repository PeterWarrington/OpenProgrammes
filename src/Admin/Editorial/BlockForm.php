<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use App\Admin\Form\Field;
use App\Admin\Form\Form;

/**
 * One block's fields, for the form-based editor.
 *
 * ===================== WHY THE REPEATERS ARE TEXTAREAS =====================
 *
 * Six of the eight block types contain a LIST of things - links, questions,
 * table rows, promotions, galleries, clips - and App\Admin\Form has no
 * collection field, because symfony/form is not installed and a hand-written
 * stand-in for `CollectionType` (add/remove rows, re-index on submit,
 * per-item errors) is a different and much larger project than the rest of
 * that file put together.
 *
 * So a repeater here is ONE TEXTAREA, one record per line, columns separated
 * by a pipe:
 *
 *     Radio Times review      | https://example.org/review
 *     The original broadcast  | /programmes/b006q2x0
 *
 * One convention for all six, stated on every field that uses it. It is
 * plain, it round-trips exactly, it can be pasted out of a spreadsheet, and
 * it is honest about being the simple editor rather than imitating a rich one
 * badly. The React editor edits the same payload with proper per-item
 * controls; both go through App\Admin\Editorial\BlockPayload, so neither can
 * store something the other cannot read.
 *
 * Pipes inside a value are not escapable. A pipe is rare in a title and a URL
 * cannot contain a raw one, and the alternative - an escaping scheme in a
 * textarea - trades a rare limitation for a permanent confusion.
 */
class BlockForm
{
    /** The column separator for the line-based repeater fields. */
    private const SEPARATOR = '|';

    private const REPEATER_HELP = 'One per line, columns separated by a pipe (|).';

    /**
     * @param array<string, mixed> $payload
     * @return Field[]
     */
    public function fields(string $type, array $payload): array
    {
        switch ($type) {
            case BlockTypes::PROSE:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? '')
                        ->section('Text')
                        ->help('Optional. Shown above the block; leave it blank for text that '
                            . 'runs straight on.'),
                    Field::richtext('prose', 'Body')
                        ->withValue($payload['prose'] ?? '')
                        ->help('Paragraphs, headings, lists, bold, italic and links. Anything '
                            . 'else is removed when it is saved - there is a strict allow-list, '
                            . 'and it matches exactly what the public page will render.'),
                    Field::text('image', 'Picture pid')
                        ->maxLength(15)
                        ->withValue($payload['image'] ?? '')
                        ->narrow()
                        ->section('Beside the text')
                        ->help('The pid of a picture in the library. Optional.'),
                    Field::text('imageCaption', 'Picture caption')
                        ->maxLength(255)
                        ->withValue($payload['imageCaption'] ?? '')
                        ->narrow(),
                    Field::text('clip', 'Clip pid')
                        ->maxLength(15)
                        ->withValue($payload['clip'] ?? '')
                        ->narrow()
                        ->help('The pid of a clip in the catalogue. It gets a player.'),
                    Field::select('mediaPosition', 'Side', ['left' => 'Left', 'right' => 'Right'])
                        ->required()
                        ->withValue($payload['mediaPosition'] ?? 'right')
                        ->narrow()
                        ->help('Which side of the text the picture or clip sits on.'),
                    Field::textarea('quote', 'Pull quote')
                        ->rows(3)
                        ->withValue($payload['quote'] ?? '')
                        ->section('Pull quote')
                        ->help('Optional. Set in large type with a quote mark.'),
                    Field::text('quoteAttribution', 'Attributed to')
                        ->maxLength(255)
                        ->withValue($payload['quoteAttribution'] ?? '')
                        ->narrow(),
                ];

            case BlockTypes::IMAGE:
                return [
                    Field::text('image', 'Picture pid')
                        ->required()
                        ->maxLength(15)
                        ->withValue($payload['image'] ?? '')
                        ->narrow()
                        ->help('The pid of a picture in the library - the Pictures section '
                            . 'lists them.'),
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? '')
                        ->narrow(),
                    Field::text('caption', 'Caption')
                        ->maxLength(255)
                        ->withValue($payload['caption'] ?? '')
                        ->help('Shown under the picture.'),
                ];

            case BlockTypes::LINKS:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? '')
                        ->help('Defaults to "Related links".'),
                    Field::textarea('links', 'Links')
                        ->rows(8)
                        ->withValue($this->linesFor(BlockTypes::LINKS, $payload))
                        ->help(self::REPEATER_HELP . ' Text | address. An address off this site '
                            . 'is labelled with its host automatically.'),
                ];

            case BlockTypes::FAQ:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? ''),
                    Field::textarea('intro', 'Introduction')
                        ->rows(3)
                        ->withValue($payload['intro'] ?? '')
                        ->help('Plain text, above the questions.'),
                    Field::textarea('questions', 'Questions')
                        ->rows(10)
                        ->withValue($this->linesFor(BlockTypes::FAQ, $payload))
                        ->help(self::REPEATER_HELP . ' Question | answer. The answer may use the '
                            . 'same formatting as a text block.'),
                ];

            case BlockTypes::TABLE:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? ''),
                    Field::text('headings', 'Column headings')
                        ->withValue(implode(' | ', (array) ($payload['headings'] ?? [])))
                        ->help('Up to three, separated by a pipe (|).'),
                    Field::textarea('rows', 'Rows')
                        ->rows(10)
                        ->withValue($this->linesFor(BlockTypes::TABLE, $payload))
                        ->help(self::REPEATER_HELP . ' One row per line, one cell per column.'),
                ];

            case BlockTypes::PROMOTIONS:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? ''),
                    Field::select('layout', 'Layout', ['list' => 'List', 'grid' => 'Grid'])
                        ->required()
                        ->withValue($payload['layout'] ?? 'list')
                        ->narrow(),
                    Field::textarea('promotions', 'Promotions')
                        ->rows(8)
                        ->withValue($this->linesFor(BlockTypes::PROMOTIONS, $payload))
                        ->help(self::REPEATER_HELP . ' Title | address | picture pid | one line '
                            . 'of description.'),
                ];

            case BlockTypes::GALLERIES:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? '')
                        ->help('Defaults to "Galleries".'),
                    Field::textarea('galleries', 'Gallery pids')
                        ->rows(5)
                        ->withValue($this->linesFor(BlockTypes::GALLERIES, $payload))
                        ->help('One pid per line. A gallery that no longer exists is left out '
                            . 'rather than shown empty.'),
                ];

            case BlockTypes::CLIPS:
                return [
                    Field::text('title', 'Heading')
                        ->maxLength(255)
                        ->withValue($payload['title'] ?? ''),
                    Field::textarea('clips', 'Clips')
                        ->rows(6)
                        ->withValue($this->linesFor(BlockTypes::CLIPS, $payload))
                        ->help(self::REPEATER_HELP . ' Clip pid | caption. One clip gets a '
                            . 'player; several get a carousel.'),
                ];
        }

        return [];
    }

    /**
     * Read a submitted block form back into the raw shape
     * BlockPayload::normalise() expects.
     *
     * @return array<string, mixed>
     */
    public function submitted(string $type, Form $form): array
    {
        switch ($type) {
            case BlockTypes::PROSE:
                return [
                    'title' => $form->getString('title'),
                    'prose' => $form->getString('prose'),
                    'image' => $form->getString('image'),
                    'imageCaption' => $form->getString('imageCaption'),
                    'quote' => $form->getString('quote'),
                    'quoteAttribution' => $form->getString('quoteAttribution'),
                    'clip' => $form->getString('clip'),
                    'mediaPosition' => $form->getString('mediaPosition'),
                ];

            case BlockTypes::IMAGE:
                return [
                    'title' => $form->getString('title'),
                    'image' => $form->getString('image'),
                    'caption' => $form->getString('caption'),
                ];

            case BlockTypes::LINKS:
                return [
                    'title' => $form->getString('title'),
                    'links' => $this->rows($form->getString('links'), ['title', 'url']),
                ];

            case BlockTypes::FAQ:
                return [
                    'title' => $form->getString('title'),
                    'intro' => $form->getString('intro'),
                    'questions' => $this->rows($form->getString('questions'), ['question', 'answer']),
                ];

            case BlockTypes::TABLE:
                $headings = array_map('trim', explode(self::SEPARATOR, $form->getString('headings')));

                return [
                    'title' => $form->getString('title'),
                    'headings' => array_values(array_filter($headings, function (string $h): bool {
                        return $h !== '';
                    })),
                    'rows' => $this->cells($form->getString('rows')),
                ];

            case BlockTypes::PROMOTIONS:
                return [
                    'title' => $form->getString('title'),
                    'layout' => $form->getString('layout'),
                    'promotions' => $this->rows(
                        $form->getString('promotions'),
                        ['promotionTitle', 'url', 'promotedItemId', 'shortSynopsis']
                    ),
                ];

            case BlockTypes::GALLERIES:
                return [
                    'title' => $form->getString('title'),
                    'galleries' => $this->lines($form->getString('galleries')),
                ];

            case BlockTypes::CLIPS:
                return [
                    'title' => $form->getString('title'),
                    'clips' => $this->rows($form->getString('clips'), ['pid', 'caption']),
                ];
        }

        return [];
    }

    // ===================================================================

    /**
     * Render a repeater payload back to its line-based form, so re-opening a
     * block shows what was saved rather than an empty box.
     *
     * @param array<string, mixed> $payload
     */
    private function linesFor(string $type, array $payload): string
    {
        switch ($type) {
            case BlockTypes::LINKS:
                return $this->joinRows($payload['links'] ?? [], ['title', 'url']);
            case BlockTypes::FAQ:
                return $this->joinRows($payload['questions'] ?? [], ['question', 'answer']);
            case BlockTypes::TABLE:
                $lines = [];
                foreach ((array) ($payload['rows'] ?? []) as $row) {
                    $lines[] = implode(' ' . self::SEPARATOR . ' ', (array) $row);
                }

                return implode("\n", $lines);
            case BlockTypes::PROMOTIONS:
                return $this->joinRows(
                    $payload['promotions'] ?? [],
                    ['promotionTitle', 'url', 'promotedItemId', 'shortSynopsis']
                );
            case BlockTypes::GALLERIES:
                return implode("\n", (array) ($payload['galleries'] ?? []));
            case BlockTypes::CLIPS:
                return $this->joinRows($payload['clips'] ?? [], ['pid', 'caption']);
        }

        return '';
    }

    /**
     * @param mixed $records
     * @param string[] $keys
     */
    private function joinRows($records, array $keys): string
    {
        if (!is_array($records)) {
            return '';
        }

        $lines = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $cells = [];
            foreach ($keys as $key) {
                $cells[] = (string) ($record[$key] ?? '');
            }
            // Trailing empties are dropped so a two-column record does not
            // come back as "a | b |  | ".
            while ($cells && end($cells) === '') {
                array_pop($cells);
            }
            $lines[] = implode(' ' . self::SEPARATOR . ' ', $cells);
        }

        return implode("\n", $lines);
    }

    /**
     * @param string[] $keys
     * @return array[]
     */
    private function rows(string $text, array $keys): array
    {
        $records = [];
        foreach ($this->lines($text) as $line) {
            $cells = array_map('trim', explode(self::SEPARATOR, $line));
            $record = [];
            foreach ($keys as $index => $key) {
                $record[$key] = $cells[$index] ?? '';
            }
            $records[] = $record;
        }

        return $records;
    }

    /** @return array[] */
    private function cells(string $text): array
    {
        $rows = [];
        foreach ($this->lines($text) as $line) {
            $rows[] = array_map('trim', explode(self::SEPARATOR, $line));
        }

        return $rows;
    }

    /** @return string[] */
    private function lines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        return array_values(array_filter(array_map('trim', $lines), function (string $line): bool {
            return $line !== '';
        }));
    }
}
