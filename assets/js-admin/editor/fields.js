// =============================================================================
// Plain-text fields, edited where they are.
// =============================================================================
//
// A title, a synopsis, a gallery's description. These are not rich text and
// never will be: the public templates render them ESCAPED, so there is no
// HTML to store, nothing for App\Admin\Editorial\HtmlSanitiser to do, and
// extending editing to programme pages and promotions did not widen its job
// by a single tag. Rich HTML stays confined to the two content-block fields
// that have always had it.
//
// So this is deliberately not an editor. It is `contenteditable` on the
// element the template already rendered, with every way of entering markup
// taken away:
//
//   * `contenteditable="plaintext-only"` where the browser has it, which
//     makes a paste arrive as words;
//   * Enter means "done" on a single-line field, because a title with a line
//     break in it is a title that will render with a space in it and look
//     like a typing mistake nobody can see;
//   * on blur, the text is sent; the server answers with what it STORED and
//     that is what goes back on the page, so a value the server trimmed or
//     cut to length corrects itself on screen rather than at the next reload.

const EDITABLE_CLASS = 'wy-is-editable';

export class InlineFields {
    /**
     * @param {{save: Function, onStatus: Function}} hooks
     */
    constructor(hooks) {
        this.hooks = hooks;
        this.bound = [];
    }

    /** Make every marked field on the page editable. */
    attach(root) {
        const nodes = (root || document).querySelectorAll('[data-edit-field]');

        Array.prototype.forEach.call(nodes, (element) => this.bind(element));
    }

    detach() {
        this.bound.forEach(({ element, handlers }) => {
            element.classList.remove(EDITABLE_CLASS);
            element.removeAttribute('contenteditable');
            Object.entries(handlers).forEach(([name, fn]) => element.removeEventListener(name, fn));
        });
        this.bound = [];
    }

    bind(element) {
        const subject = element.getAttribute('data-edit-subject') || '';
        const field = element.getAttribute('data-edit-field') || '';
        if (subject === '' || field === '') {
            return;
        }

        const multiline = element.getAttribute('data-edit-kind') === 'multiline';
        const label = element.getAttribute('data-edit-label') || field;
        const suppressNavigation = element.getAttribute('data-edit-nonav') === '1';

        element.classList.add(EDITABLE_CLASS);
        // plaintext-only is what stops a paste bringing markup with it. Where
        // it is not supported the attribute falls back to `true`, and the
        // server's plain-text pass is the real guarantee either way.
        element.setAttribute('contenteditable', 'plaintext-only');
        if (element.getAttribute('contenteditable') !== 'plaintext-only') {
            element.setAttribute('contenteditable', 'true');
        }
        element.setAttribute('role', 'textbox');
        element.setAttribute('aria-label', label);
        if (multiline) {
            element.setAttribute('aria-multiline', 'true');
        }

        let original = element.textContent;

        const handlers = {
            focus: () => {
                original = element.textContent;
                if (this.hooks.onStatus) {
                    this.hooks.onStatus(label + ' - press Escape to leave it as it was');
                }
            },
            keydown: (event) => {
                if (event.key === 'Escape') {
                    element.textContent = original;
                    element.blur();
                    event.preventDefault();
                    return;
                }
                if (event.key === 'Enter' && !multiline) {
                    event.preventDefault();
                    element.blur();
                }
            },
            click: (event) => {
                // An editable <a> still navigates on click in some browsers,
                // which would take the person off the page mid-word. The
                // masthead programme name is the case this is for.
                if (suppressNavigation) {
                    event.preventDefault();
                }
            },
            blur: () => {
                const value = element.textContent.replace(/\s+/g, ' ').trim();
                if (value === original.replace(/\s+/g, ' ').trim()) {
                    if (this.hooks.onStatus) {
                        this.hooks.onStatus('');
                    }
                    return;
                }

                this.hooks.save({ subject, field, value, label })
                    .then((answer) => {
                        if (answer && typeof answer.value === 'string') {
                            element.textContent = answer.value;
                            original = answer.value;
                        }
                        if (answer && answer.reload) {
                            window.location.reload();
                        }
                    })
                    .catch(() => {
                        // Put the old value back. An editor who has been told
                        // the save failed and is still looking at the new
                        // text has no way of knowing which one is real.
                        element.textContent = original;
                    });
            },
        };

        Object.entries(handlers).forEach(([name, fn]) => element.addEventListener(name, fn));
        this.bound.push({ element, handlers });
    }
}
