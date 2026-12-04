<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

/**
 * "Is this render an editing render, and what is being edited?"
 *
 * ===================== WHY THIS EXISTS AT ALL =============================
 *
 * The editing surface IS the public page. There is no second renderer, no
 * editor-flavoured copy of a block template and no JavaScript that knows what
 * a promotion looks like - because every one of those drifts from the real
 * templates, and that drift was the reported bug ("the wysiwyg preview
 * doesn't work correctly but previewing does show it correctly").
 *
 * So App\Admin\Wysiwyg\PageRenderer runs the REAL public controller through a
 * sub-request and the real Twig templates render the answer. This object is
 * the one bit of state that tells those templates they are being rendered for
 * editing, which is all they need to know: when it says yes, the handful of
 * `{{ edit_field(...) }}` / `{{ edit_region(...) }}` calls added to them emit
 * `data-edit-*` attributes, and when it says no they emit the empty string and
 * the markup is byte-for-byte what it has always been.
 *
 * That property is mechanically checked - see
 * `local/bin/wysiwyg-structural-identity.sh`, which fetches the editing page
 * and the public page for the same document, removes the `data-edit-*`
 * attributes and the one delimited shell block, and diffs what is left. It
 * has to come out empty, and if anyone ever renders an editing-only element
 * from a public template it will stop coming out empty.
 *
 * ===================== SUBJECTS ===========================================
 *
 * A subject is `kind:id` - `document:1`, `programme:42`, `promotion:7`,
 * `nav:programme` - and it is what a `data-edit-*` attribute carries so the
 * browser can name what it is saving without the client having to work it
 * out. One page can carry several: an article's own title is `document:1`
 * while the masthead above it belongs to `programme:42`.
 *
 * A render is NOT editing unless something switched it on. The default is
 * off, every public request leaves it off, and nothing in the public
 * container graph can turn it on - only App\Admin\Wysiwyg\PageRenderer does,
 * from behind the admin firewall, and it switches it back off in a `finally`.
 */
class EditingContext
{
    /** @var bool */
    private $editing = false;

    /** @var string */
    private $subjectKind = '';

    /** @var string */
    private $subjectId = '';

    /**
     * Extra per-render facts the editing shell needs that are not in the
     * page: the document's state, where "stop editing" goes, and so on.
     *
     * @var array<string, mixed>
     */
    private $shell = [];

    /**
     * @param array<string, mixed> $shell
     */
    public function begin(string $subjectKind, string $subjectId, array $shell = []): void
    {
        $this->editing = true;
        $this->subjectKind = $subjectKind;
        $this->subjectId = $subjectId;
        $this->shell = $shell;
    }

    public function end(): void
    {
        $this->editing = false;
        $this->subjectKind = '';
        $this->subjectId = '';
        $this->shell = [];
    }

    public function isEditing(): bool
    {
        return $this->editing;
    }

    /** `kind:id`, or '' when not editing. */
    public function subject(): string
    {
        if (!$this->editing || $this->subjectKind === '') {
            return '';
        }

        return $this->subjectKind . ':' . $this->subjectId;
    }

    public function subjectKind(): string
    {
        return $this->editing ? $this->subjectKind : '';
    }

    public function subjectId(): string
    {
        return $this->editing ? $this->subjectId : '';
    }

    /** @return array<string, mixed> */
    public function shell(): array
    {
        return $this->shell;
    }
}
