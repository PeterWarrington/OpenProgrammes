// =============================================================================
// TAKING A FORM CONTROL OVER, AND GIVING IT BACK.
// =============================================================================
//
// The DOM half of mounting a picker on a form screen, kept apart from the
// React half on purpose: this is the part the "it must degrade to the working
// plain select" promise actually lives in, and it is the part that can be
// TESTED WITHOUT A BROWSER.
//
// It touches no React and no `window`, and the only DOM it uses is
// querySelector, createElement, insertBefore, removeChild, getAttribute and a
// handful of properties - so tests/js/form-picker.test.js can drive it with a
// hand-written stub of that much DOM, the same way prosehtml.js is
// hand-written rather than pulling in a DOM implementation. What the test
// proves is the contract below, and the contract is the whole degradation
// story.
//
// ---------------------------------------------------------------------------
// THE CONTRACT
// ---------------------------------------------------------------------------
//
// AFTER takeOver():
//
//   * exactly ONE element in the form submits under the field's name - the
//     hidden input. The select keeps its options and its value and loses its
//     name, because two controls with one name is a POST with two values in
//     it and the server reading whichever came last.
//   * the select's wrapper is HIDDEN, never removed. Nothing is destroyed, so
//     there is always something to give back.
//   * `id="f-<name>"` moves from the select to the mount, so the error
//     summary at the top of the form - which links to `#f-<name>` - still
//     lands on the control the author has to fix rather than on a hidden
//     element.
//   * the help text the server wrote is hidden, because the picker shows it
//     again underneath itself. One field, one help text.
//
// AFTER revert():
//
//   * every one of those is undone, so what is left is the page the server
//     sent. The hidden input and the mount are gone from the document, the
//     name and the id are back on the select, the wrapper and the help text
//     are visible again.
//
// revert() is both the "Show the full list instead" button and the recovery
// path when anything in the mount throws. There is ONE way back, and it is
// used by both, because a second one would be a second thing to get wrong.

/**
 * @param {Element} wrap the `.ad-select-wrap` carrying data-admin-picker
 * @param {Document} doc
 * @return {Object|null} the takeover, or null if there is nothing to take over
 */
export function takeOver(wrap, doc) {
    const select = wrap.querySelector('select');

    // A disabled select is a field the server said cannot be changed on this
    // screen, and a searchable version of it would be a lie. A select with no
    // name submits nothing, so there is nothing to take over.
    if (!select || !select.name || select.disabled) {
        return null;
    }

    const name = select.name;
    const identifier = select.id || '';

    // The help text the server already wrote, reused rather than reworded
    // here: `templates/admin/_field.html.twig` is still the one place that
    // says it.
    const described = doc.getElementById('d-' + name);
    const helpElement = described ? described.querySelector('.ad-field__help') : null;
    const help = helpElement ? String(helpElement.textContent || '').trim() : '';

    const store = doc.createElement('input');
    store.type = 'hidden';
    store.name = name;
    store.value = select.value;

    const mount = doc.createElement('div');
    mount.className = 'ad-picker-host';

    select.name = '';
    if (identifier) {
        select.removeAttribute('id');
        mount.id = identifier;
    }
    if (helpElement) {
        helpElement.hidden = true;
    }
    wrap.hidden = true;
    wrap.parentNode.insertBefore(store, wrap);
    wrap.parentNode.insertBefore(mount, wrap.nextSibling);

    let reverted = false;

    return {
        select,
        store,
        mount,
        help,
        name,
        job: wrap.getAttribute('data-admin-picker') || '',
        label: wrap.getAttribute('data-admin-picker-label') || '',
        exclude: wrap.getAttribute('data-admin-picker-exclude') || '',
        required: wrap.hasAttribute('data-admin-picker-required'),

        /**
         * What this field's label is for an id, or '' when that id is not one
         * of the options.
         *
         * The options ARE the server's list of what this field accepts -
         * App\Admin\Form\Form::handle() refuses a select value that is not
         * one of them - so this is how a picker result is checked against the
         * field before anything is submitted.
         */
        labelOf(id) {
            const option = select.querySelector(
                'option[value="' + String(id).replace(/"/g, '') + '"]'
            );

            return option ? String(option.textContent || '').trim() : '';
        },

        /** Add an option the server will now accept (a just-uploaded picture). */
        addOption(id, label) {
            if (this.labelOf(id)) {
                return;
            }
            const option = doc.createElement('option');
            option.value = String(id);
            option.textContent = label;
            select.appendChild(option);
        },

        /** Put the chosen id where the form will post it. */
        set(id) {
            store.value = id === null || id === undefined ? '' : String(id);
            select.value = store.value;
        },

        /** Give the control back. Idempotent. */
        revert() {
            if (reverted) {
                return;
            }
            reverted = true;

            select.name = name;
            if (identifier) {
                mount.removeAttribute('id');
                select.id = identifier;
            }
            if (helpElement) {
                helpElement.hidden = false;
            }
            wrap.hidden = false;
            if (store.parentNode) {
                store.parentNode.removeChild(store);
            }
            if (mount.parentNode) {
                mount.parentNode.removeChild(mount);
            }
        },
    };
}
