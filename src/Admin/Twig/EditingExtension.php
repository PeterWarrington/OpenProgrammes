<?php
declare(strict_types = 1);

namespace App\Admin\Twig;

use App\Admin\Wysiwyg\EditingContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The three functions the PUBLIC templates gained so that they can also be
 * the editing surface.
 *
 *     {{ edit_field('title') }}        a plain-text field, edited in place
 *     {{ edit_region('body') }}        a region a richer editor mounts into
 *     {% if editing() %} ... {% endif %}
 *
 * ===================== THE CONTRACT ======================================
 *
 * When this is not an editing render - which is every public request, always
 * - each of these returns the EMPTY STRING, and `editing()` is false. The
 * markup a reader gets is therefore unchanged, to the byte. That is not a
 * hope: `local/bin/wysiwyg-structural-identity.sh` strips the `data-edit-*`
 * attributes out of an editing render and diffs the remainder against the
 * public render of the same page, and an empty diff is the proof that the two
 * surfaces cannot disagree about anything, because they are one surface.
 *
 * `{% if editing() %}` is the dangerous one, because it is the way to break
 * that property - an editing-only <div> in a public template would survive
 * attribute-stripping and show up in the diff. It is used for exactly nothing
 * at the time of writing, and the structural-identity check is what keeps it
 * that way.
 *
 * ===================== WHAT AN ATTRIBUTE SAYS =============================
 *
 *     data-edit-subject="document:1"   what owns this value
 *     data-edit-field="title"          which value
 *     data-edit-kind="text"            text | multiline
 *     data-edit-label="Title"          what to call it, in the reader's words
 *
 * The subject defaults to whatever App\Admin\Wysiwyg\EditingContext says the
 * page is about, so the common case in a template is a bare field name. Pass
 * `subject` when the value belongs to something else on the same page - the
 * programme in the masthead above an article, say.
 *
 * Values are escaped, in the one place, with ENT_QUOTES, because a title with
 * an apostrophe in it is not a reason for a page to come apart.
 */
class EditingExtension extends AbstractExtension
{
    /** @var EditingContext */
    private $context;

    public function __construct(EditingContext $context)
    {
        $this->context = $context;
    }

    /** @return TwigFunction[] */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('editing', [$this, 'isEditing']),
            new TwigFunction('edit_field', [$this, 'field'], ['is_safe' => ['html']]),
            new TwigFunction('edit_region', [$this, 'region'], ['is_safe' => ['html']]),
        ];
    }

    public function isEditing(): bool
    {
        return $this->context->isEditing();
    }

    /**
     * @param array<string, mixed> $options kind, label, subject, placeholder
     */
    public function field(string $field, array $options = []): string
    {
        if (!$this->context->isEditing()) {
            return '';
        }

        $kind = (string) ($options['kind'] ?? 'text');

        return $this->attributes([
            'data-edit-subject' => (string) ($options['subject'] ?? $this->context->subject()),
            'data-edit-field' => $field,
            'data-edit-kind' => $kind === 'multiline' ? 'multiline' : 'text',
            'data-edit-label' => (string) ($options['label'] ?? ''),
            'data-edit-placeholder' => (string) ($options['placeholder'] ?? ''),
            // `nonav` is for a field that is also a LINK - the programme name
            // in the masthead, a featured item's title. An editable <a> still
            // navigates on click in some browsers, which would take somebody
            // off the page mid-word.
            'data-edit-nonav' => !empty($options['nonav']) ? '1' : '',
        ]);
    }

    /**
     * @param array<string, mixed> $options label, subject, plus anything the
     *                                      region's own editor needs, which
     *                                      is passed through as data-edit-*
     */
    public function region(string $region, array $options = []): string
    {
        if (!$this->context->isEditing()) {
            return '';
        }

        $attributes = [
            'data-edit-subject' => (string) ($options['subject'] ?? $this->context->subject()),
            'data-edit-region' => $region,
            'data-edit-label' => (string) ($options['label'] ?? ''),
        ];

        foreach ($options as $key => $value) {
            if (in_array($key, ['subject', 'label'], true)) {
                continue;
            }

            // ===================== WHY Stringable IS ACCEPTED =============
            //
            // Because the obvious thing a template passes is a Pid, and
            // `BBC\...\Domain\Entity\Promotion::getPid()` returns a `Pid`
            // VALUE OBJECT rather than a string. The earlier rule was
            // `!is_scalar($value) && continue`, which SILENTLY DROPPED it:
            // `edit_region('promotion', {item: promotion.getPid()})` emitted
            // `data-edit-region` and `data-edit-position` and no
            // `data-edit-item` at all, so the card rendered, looked marked
            // up, and could not be selected. Nothing failed and nothing said
            // why.
            //
            // Every value object in this domain - Pid, Nid, Sid, Mid,
            // PartialDate - has a __toString, and a template asking for one
            // in an attribute means its string form. So the cast is done
            // here, once, rather than every template remembering `~ ''`.
            if (is_object($value) && method_exists($value, '__toString')) {
                $value = (string) $value;
            }

            if (!is_scalar($value)) {
                continue;
            }
            // `slot` => data-edit-slot. Hyphens, not camelCase, because that
            // is what a data attribute is spelled like in HTML.
            $attributes['data-edit-' . $this->hyphenate((string) $key)] = (string) $value;
        }

        return $this->attributes($attributes);
    }

    /**
     * One leading space, then `k="v"` pairs. Empty values are omitted rather
     * than written as `=""`, so the attribute set stays as small as the thing
     * it describes.
     *
     * @param array<string, string> $attributes
     */
    private function attributes(array $attributes): string
    {
        $parts = [];
        foreach ($attributes as $name => $value) {
            if ($value === '') {
                continue;
            }
            $parts[] = $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        }

        return $parts ? ' ' . implode(' ', $parts) : '';
    }

    private function hyphenate(string $key): string
    {
        $hyphenated = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $key);

        return strtolower(is_string($hyphenated) ? $hyphenated : $key);
    }
}
