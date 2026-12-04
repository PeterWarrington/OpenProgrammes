<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

/**
 * The block palette: which of the thirteen content-block types an editor can
 * actually place, and what each one is for.
 *
 * ONE declaration, consumed by three things that would otherwise drift: the
 * block editor's palette, the server-side payload normaliser
 * (App\Admin\Editorial\BlockPayload) and the factory that turns a stored row
 * back into a domain object (App\Admin\Editorial\BlockFactory).
 *
 * ===================== WHY EIGHT AND NOT THIRTEEN =========================
 *
 * The thirteen types in App\ExternalApi\Isite\Domain\ContentBlock split
 * cleanly in two. Eight render from this application's own data - prose,
 * pictures, links, questions, a table, promotions, galleries and clips - and
 * those are the palette below. Five are embeds of external services that no
 * longer exist for this application and have nothing to point at:
 *
 *   Quiz                an IDT quiz, fetched through App\ExternalApi\IdtQuiz
 *                       (IdtQuizStubService: returns nothing)
 *   Telescope           a vote widget, needing the account-wrapper script
 *                       that `app.vote.accountwrapperurl` is empty for
 *   Touchcast           a Touchcast embed
 *   ThirdParty          an arbitrary iframe, which is author-supplied
 *                       framing of a third-party origin and is not something
 *                       to add to a publishing tool without a URL policy
 *   InteractiveActivity a game loaded from an external CDN
 *
 * The domain classes and their presenters stay - they are not ours to delete
 * and a future wave may give any of them something local to point at - but
 * they are not offered, and BlockFactory does not build them. A payload of
 * one of those types in the database is logged and skipped rather than
 * rendered half-made.
 */
class BlockTypes
{
    public const PROSE = 'prose';
    public const PULL_QUOTE = 'pullQuote';
    public const IMAGE = 'image';
    public const LINKS = 'links';
    public const FAQ = 'faq';
    public const TABLE = 'table';
    public const PROMOTIONS = 'promotions';
    public const GALLERIES = 'galleries';
    public const CLIPS = 'clips';

    /**
     * value => [label, what it is for]
     *
     * The descriptions are written for the person placing the block, and are
     * what the editor's palette shows. "Prose" is called "Text" there,
     * because that is what it is.
     *
     * @var array<string, array{label: string, blurb: string}>
     */
    private const TYPES = [
        self::PROSE => [
            'label' => 'Text',
            'blurb' => 'Paragraphs, headings, lists and links. A text block is text: a picture '
                . 'or a pull quote is a block of its own.',
        ],
        self::PULL_QUOTE => [
            'label' => 'Pull quote',
            'blurb' => 'A line worth repeating, set apart, with who said it.',
        ],
        self::IMAGE => [
            'label' => 'Picture',
            'blurb' => 'One picture from the library, full width, with a caption.',
        ],
        self::LINKS => [
            'label' => 'Links',
            'blurb' => 'A list of links. Anything off this site is labelled with its host.',
        ],
        self::FAQ => [
            'label' => 'Questions',
            'blurb' => 'Questions that open and close, with an introduction above them.',
        ],
        self::TABLE => [
            'label' => 'Table',
            'blurb' => 'Up to three columns of plain values, with headings.',
        ],
        self::PROMOTIONS => [
            'label' => 'Promotions',
            'blurb' => 'Picture-and-title cards pointing somewhere, as a list or a grid.',
        ],
        self::GALLERIES => [
            'label' => 'Galleries',
            'blurb' => 'Cards for galleries in the catalogue, by pid.',
        ],
        self::CLIPS => [
            'label' => 'Clips',
            'blurb' => 'One clip with a player, or several as a carousel. By pid.',
        ],
    ];

    /** @return string[] */
    public static function all(): array
    {
        return array_keys(self::TYPES);
    }

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function label(string $type): string
    {
        return self::TYPES[$type]['label'] ?? $type;
    }

    public static function blurb(string $type): string
    {
        return self::TYPES[$type]['blurb'] ?? '';
    }

    /** @return array<string, string> value => label, for a form select */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::TYPES as $type => $meta) {
            $choices[$type] = $meta['label'];
        }

        return $choices;
    }

    /**
     * A block's settings, for the editing surface's inspector.
     *
     * ===================== WHY THIS IS HERE AND NOT IN JAVASCRIPT ========
     *
     * It is the SAME declaration the form screens are built from
     * (App\Admin\Editorial\BlockForm) and the same one BlockPayload
     * normalises against. Declaring it a third time in the editor's
     * JavaScript would be the third copy of a list that must agree with the
     * other two, and the failure mode of it disagreeing is a field the
     * inspector offers and the server silently discards. So the inspector is
     * GENERATED from this, over the palette endpoint.
     *
     * `kind` is what the inspector draws, in words about the content rather
     * than about the storage:
     *
     *   text      one line
     *   multiline a few lines
     *   choice    one of `options`
     *   picture   a picture from the library, chosen by looking at it
     *   clip      a clip, named the way a reader meets it
     *   list      a repeating list of `columns`
     *
     * `prose` is absent from the Text block's list ON PURPOSE: the words of a
     * prose block are edited IN THE PAGE, in the one editor, which is the
     * whole point of this wave. Putting them in the inspector as well would
     * be the old editor again, in a smaller box.
     *
     * @return array<string, array[]>
     */
    private const FIELDS = [
        // A TEXT BLOCK IS TEXT.
        //
        // The vendor domain object App\ExternalApi\Isite\Domain
        // \ContentBlock\Prose takes a picture, a caption, a quote, an
        // attribution, a clip and a side to put them on, all as fields of the
        // text block - which is why editing a pull quote used to mean opening
        // a paragraph's settings. Those fields are no longer OFFERED here: a
        // picture is an `image` block, a quote is a `pullQuote` block, and
        // each is added, selected, reordered and deleted like any other.
        //
        // They are still READ and still WRITTEN (see BlockPayload), because
        // documents already exist that carry them and the form screens still
        // edit them. The editor offers to split one out into its own block
        // instead - deliberately on a button rather than on loading, because
        // decomposing somebody's page silently would change what it looks
        // like without them asking; see the note on getStandaloneAppearance()
        // below.
        self::PROSE => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text',
                'help' => 'Optional. Leave it blank for text that runs straight on.'],
        ],
        self::PULL_QUOTE => [
            ['name' => 'quote', 'label' => 'The quote', 'kind' => 'multiline'],
            ['name' => 'quoteAttribution', 'label' => 'Said by', 'kind' => 'text'],
        ],
        self::IMAGE => [
            ['name' => 'image', 'label' => 'Picture', 'kind' => 'picture'],
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'caption', 'label' => 'Caption', 'kind' => 'text'],
        ],
        self::LINKS => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'links', 'label' => 'Links', 'kind' => 'list', 'columns' => [
                ['name' => 'title', 'label' => 'What it is called'],
                ['name' => 'url', 'label' => 'Where it goes'],
            ]],
        ],
        self::FAQ => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'intro', 'label' => 'Introduction', 'kind' => 'multiline'],
            ['name' => 'questions', 'label' => 'Questions', 'kind' => 'list', 'columns' => [
                ['name' => 'question', 'label' => 'Question'],
                ['name' => 'answer', 'label' => 'Answer', 'kind' => 'multiline'],
            ]],
        ],
        self::TABLE => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'headings', 'label' => 'Column headings', 'kind' => 'strings',
                'help' => 'Up to three.'],
            ['name' => 'rows', 'label' => 'Rows', 'kind' => 'grid'],
        ],
        self::PROMOTIONS => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'layout', 'label' => 'Shown as', 'kind' => 'choice',
                'options' => [['value' => 'list', 'label' => 'A list'], ['value' => 'grid', 'label' => 'A grid']]],
            ['name' => 'promotions', 'label' => 'Featured items', 'kind' => 'list', 'columns' => [
                ['name' => 'promotionTitle', 'label' => 'Title'],
                ['name' => 'url', 'label' => 'Where it goes'],
                ['name' => 'shortSynopsis', 'label' => 'Description', 'kind' => 'multiline'],
                ['name' => 'promotedItemId', 'label' => 'Picture', 'kind' => 'picture'],
            ]],
        ],
        self::GALLERIES => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'galleries', 'label' => 'Galleries', 'kind' => 'strings',
                'help' => 'One gallery reference per line.'],
        ],
        self::CLIPS => [
            ['name' => 'title', 'label' => 'Heading', 'kind' => 'text'],
            ['name' => 'clips', 'label' => 'Clips', 'kind' => 'list', 'columns' => [
                ['name' => 'pid', 'label' => 'Clip', 'kind' => 'clip'],
                ['name' => 'caption', 'label' => 'Caption'],
            ]],
        ],
    ];

    /** @return array[] */
    public static function fields(string $type): array
    {
        return self::FIELDS[$type] ?? [];
    }

    /**
     * The fields a Text block can still be CARRYING from before a picture and
     * a quote were blocks of their own.
     *
     * The editor uses this to offer "split this out", and to say so on a
     * block that has one. It is not a palette and it is not a form.
     *
     * @return string[]
     */
    public static function carriedProseFields(): array
    {
        return ['image', 'imageCaption', 'quote', 'quoteAttribution', 'clip', 'mediaPosition'];
    }

    /**
     * WHAT CHANGES WHEN A CARRIED PICTURE BECOMES ITS OWN BLOCK.
     *
     * It is not nothing, and it is worth saying plainly.
     *
     * A picture carried BY a Text block renders inside
     * `@Ds2013/.../ContentBlock/Prose/prose.html.twig`, in a
     * `<div class="1/2@bpw pull--{left|right}-spaced@bpw">` - half width,
     * FLOATED beside the paragraphs, which is what `mediaPosition` is for.
     *
     * A standalone `image` block renders from
     * `@Ds2013/.../ContentBlock/Image/image.html.twig`, which is the block's
     * own full-width component with the caption underneath.
     *
     * So splitting a carried picture out MOVES it: beside the text becomes
     * under it. Same for a pull quote, which goes from a floated
     * `blockquote.full-quote` to the same blockquote full width.
     *
     * Offering "beside the text" on the picture block would need
     * image.html.twig to grow a floated variant - a change to a public
     * template that would alter the rendering of every existing picture
     * block - so it is NOT done here, and this is the sentence the editor
     * shows instead.
     */
    public const SPLIT_WARNING = 'It will move from beside the text to underneath it: a block '
        . 'of its own is full width, and a picture or quote carried by a text block is floated '
        . 'beside the paragraphs.';

    /**
     * The palette, as the JSON API hands it to the editor.
     *
     * @return array[]
     */
    public static function describe(): array
    {
        $described = [];
        foreach (self::TYPES as $type => $meta) {
            $described[] = [
                'type' => $type,
                'label' => $meta['label'],
                'blurb' => $meta['blurb'],
                'fields' => self::fields($type),
            ];
        }

        return $described;
    }
}
