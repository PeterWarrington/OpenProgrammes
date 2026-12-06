// =============================================================================
// REGIONS: somewhere to add a thing, injected into the page after it loaded.
// =============================================================================
//
// A programme page's layout is the SITE's, not the author's (section 4 of
// docs/admin-editing-design.md). So editing one is not a block document - it
// is direct manipulation of defined regions, each of which declares what it
// accepts. The templates mark those regions with `edit_region()`, which emits
// `data-edit-region` on an element that is already in the published page and
// returns the empty string when this is not an editing render.
//
// EVERYTHING THIS FILE PUTS ON THE PAGE IS PUT THERE BY JAVASCRIPT, AFTER
// MOUNT. That is not a style preference, it is the thing that keeps the
// editor honest:
//
//     local/bin/wysiwyg-structural-identity.sh fetches the editing render and
//     the published render of the same page, strips every `data-edit-*`
//     attribute and the one delimited shell block, and requires what is left
//     to be IDENTICAL.
//
// A server-rendered "add one here" placeholder is an element the published
// page does not have. It would survive attribute-stripping, the diff would
// stop coming out empty, and the proof that the editing surface cannot drift
// from the real page - which is the entire reason this editor exists, after a
// reported bug that was exactly that drift - would be gone. So the served
// markup stays byte-identical and the affordances appear a tick later. This
// is the same reasoning behind doing the in-site link rewriting client-side.
//
// ---------------------------------------------------------------------------
// THE INVISIBLE EMPTY REGION
// ---------------------------------------------------------------------------
//
// The first of the three catches in section 7. A programme with no featured
// items renders NO panel at all - the templates wrap the whole thing in
// `{% if promotions or clips or galleries %}` - so there is nothing to click
// and nothing to hover. An author would conclude the feature does not exist.
//
// The regions are therefore marked on an element that renders
// UNCONDITIONALLY (the supporting-content wrapper, the side column, the
// episode-list box) rather than on the list inside it, and this file reveals
// a place to add one whether or not the list is there. A region holding
// nothing gets a visible invitation with a sentence; a region holding
// something gets a quieter button after the last item.

import { orderable } from './dragorder.js';

const ROOT_CLASS = 'wy-region';
const EMPTY_CLASS = 'wy-region--empty';
const AFFORDANCE = 'wy-affordance';
const NAV_CLASS = 'wy-nav-item';

/**
 * What each kind of region offers, in the author's words.
 *
 * REGION-AWARE, which is the point: "standing in the promotions area offers a
 * featured item; standing in the availability panel does not. The author
 * experiences this as 'this goes here, that does not', which is normal in any
 * editor." The server says what a region accepts via `data-edit-accepts`;
 * this is only the wording.
 */
const OFFERS = {
    promotion: {
        add: 'Add a featured item',
        empty: 'Nothing is featured on this page yet.',
        emptyHint: 'A featured item is a card with a headline, a picture and somewhere it goes.',
    },
    episode: {
        add: 'Add an episode',
        empty: 'This programme has no episodes yet.',
        // Said out loud, because otherwise reordering feels arbitrary
        // (section 8). The list is the programme's children; adding one does
        // not add a row to a list, it creates an episode that then appears
        // here.
        emptyHint: 'This list is the programme’s episodes themselves, not an '
            + 'arrangement of them — adding one creates an episode, which then appears here.',
    },
    person: {
        add: 'Add a credit',
        empty: 'Nobody is credited on this yet.',
        emptyHint: 'A credit is a person, what they were credited as, and where they come in '
            + 'the list.',
    },
    // A COLLECTION OR A SEASON, which is why the words are not "collection".
    // Both are groups whose content is their membership rows and both render
    // templates/find_by_pid/group.html.twig, so this one sentence is read by
    // an author standing on either page. `data-edit-label` on the region
    // itself is what names the particular one ("In this collection", "In this
    // season") - see the controllers.
    member: {
        add: 'Put something in here',
        empty: 'There is nothing in here yet.',
        // Said because it is the distinction the whole membership table
        // exists for, and getting it wrong produces a page that renders and
        // is empty.
        emptyHint: 'What is in here is membership, not where a thing lives — taking '
            + 'something out does not move or delete it.',
    },
    picture: {
        add: 'Add a picture',
        empty: 'This gallery has no pictures in it yet.',
        emptyHint: 'A gallery holds pictures by membership, so adding one here does not move '
            + 'it out of the picture library.',
    },
    // NOT a region that contains things: the availability panel holds the
    // programme's own description and picture, so the affordance OPENS them
    // rather than adding one more of them. `count` is therefore never
    // consulted for it and it never gets the empty invitation - there is
    // always exactly one description and one picture, even when both are
    // blank, and "nothing here yet" would be the wrong sentence.
    facts: {
        add: 'Description and picture',
    },
};

/**
 * THE PROGRAMME NAVIGATION STRIP, made clickable - client-side, necessarily.
 *
 * The strip is already editable: the "Navigation" button in the bar opens
 * Nav.jsx, correctly scoped to the TLEO. What it did not have was an
 * affordance ON ITSELF, and it cannot have a server-rendered one.
 *
 * `<ul class="br-nav br-nav--programme">` is built by App\Branding\SiteChrome,
 * and SiteChrome's markup is CACHED - that is the whole reason
 * App\Branding\BrandingPlaceholderResolver exists and substitutes the title
 * and the nav items into it per request. An `edit_region()` attribute written
 * into the chrome would be cached and then served to READERS. And the
 * resolver can only replace what is inside the `<ul>`, so wrapping the items
 * in an extra element would add an element the published page does not have,
 * which local/bin/wysiwyg-structural-identity.sh would catch.
 *
 * So it is injected here, after mount, like every other affordance - the same
 * constraint as the floating admin button on public pages, and the same
 * answer.
 *
 * Only `br-nav--programme`, not the bare `br-nav` above it. That one is the
 * site's own strip; this one is the programme's, which is what Nav.jsx edits
 * by default.
 *
 * An `<li class="br-nav__item">` and not a floating button, because the strip
 * is a list and a list item is what lays out correctly in it at every width -
 * the alternative is positioning something over a cached element whose height
 * this file does not know.
 *
 * @param {Function} onOpen called when the affordance is used
 * @returns {Function} removes what was injected
 */
export function markNavStrip(onOpen) {
    const strips = document.querySelectorAll('ul.br-nav--programme');
    const injected = [];

    Array.prototype.forEach.call(strips, (strip) => {
        // Idempotent: attach() is called again after a create, and two
        // buttons in the strip would read as a rendering fault.
        if (strip.querySelector('.' + NAV_CLASS)) {
            return;
        }

        const item = document.createElement('li');
        item.className = 'br-nav__item ' + NAV_CLASS;

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'wy-button wy-button--tiny ' + AFFORDANCE;
        button.textContent = 'Edit this navigation';
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            onOpen();
        });

        item.appendChild(button);
        strip.appendChild(item);
        injected.push(item);
    });

    return () => injected.forEach((element) => {
        if (element.parentNode) {
            element.parentNode.removeChild(element);
        }
    });
}

export class Regions {
    /**
     * @param {{onAdd: Function, onSelect: Function, labels: Object}} hooks
     */
    constructor(hooks) {
        this.hooks = hooks || {};
        this.injected = [];
        this.selectedKey = null;
        this.undrag = null;
    }

    /**
     * Find every marked region and give it somewhere to add a thing.
     *
     * Idempotent: calling it twice does not produce two buttons, because the
     * page is re-scanned after a create and a reload is not always what
     * happens.
     */
    attach(root) {
        this.detach();

        const scope = root || document;
        const regions = scope.querySelectorAll('[data-edit-region]');
        const cards = [];
        const handles = new Map();

        Array.prototype.forEach.call(regions, (element) => {
            const kind = element.getAttribute('data-edit-region');

            if (kind === 'promotions' || kind === 'children'
                || kind === 'credits' || kind === 'members') {
                this.container(element, kind);
            } else if (kind === 'facts') {
                this.opener(element, 'facts');
            } else if (kind === 'promotion') {
                const handle = this.item(element, 'promotion');
                if (handle) {
                    cards.push(element);
                    handles.set(element, handle);
                }
            }
            // `body` is the one document region and belongs to the block
            // editor (editor.js), not here. Anything else marked is a region
            // this wave does not offer an action for, and is left alone
            // rather than given a button that does nothing.
        });

        // DRAGGING, from the injected handle and NOT from the card.
        //
        // The card's own headline and description are `contenteditable`
        // (fields.js), and a draggable element containing an editable one
        // means selecting a word with the mouse starts a drag instead. So the
        // handle is what is draggable, and the card is only what the pointer
        // can be over - which is also why the handle exists at all rather
        // than the card being made clickable outright.
        if (cards.length > 1) {
            this.undrag = orderable(
                cards,
                (element) => element.getAttribute('data-edit-item'),
                (order) => {
                    if (this.hooks.onReorder) {
                        this.hooks.onReorder('promotion', order);
                    }
                },
                (element) => handles.get(element),
            );
        }
    }

    detach() {
        if (this.undrag) {
            this.undrag();
            this.undrag = null;
        }
        this.injected.forEach((element) => {
            if (element.parentNode) {
                element.parentNode.removeChild(element);
            }
        });
        this.injected = [];

        Array.prototype.forEach.call(
            document.querySelectorAll('.' + ROOT_CLASS),
            (element) => element.classList.remove(ROOT_CLASS, EMPTY_CLASS),
        );
    }

    /**
     * A region that OPENS something rather than adding to it.
     *
     * The availability panel is a programme's own description and picture:
     * there is always exactly one of each, even when both are blank, so there
     * is nothing to count and nothing to invite. It gets one quiet button and
     * no empty state - `wy-region--empty`'s invitation would read "nothing
     * here yet" about a field that exists and happens to be empty, which is
     * a different thing and a confusing one.
     */
    opener(element, kind) {
        const accepts = element.getAttribute('data-edit-accepts') || '';
        const offer = OFFERS[accepts];
        if (!offer) {
            return;
        }

        element.classList.add(ROOT_CLASS);

        const bar = document.createElement('div');
        bar.className = 'wy-region__bar';

        // NOT THE SAME WORDS TWICE. The availability panel's region is
        // labelled "Description and picture" and its offer is to open the
        // description and picture, so the bar read "Description and picture
        // [Description and picture]". Where they agree, the button says it
        // and the name stays quiet.
        const label = element.getAttribute('data-edit-label') || '';
        if (label && label.toLowerCase() !== (offer.add || '').toLowerCase()) {
            const name = document.createElement('span');
            name.className = 'wy-region__name';
            name.textContent = label;
            bar.appendChild(name);
        }

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'wy-button wy-button--small ' + AFFORDANCE;
        button.textContent = offer.add;
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (this.hooks.onOpen) {
                this.hooks.onOpen(accepts, element);
            }
        });
        bar.appendChild(button);

        element.insertBefore(bar, element.firstChild);
        this.injected.push(bar);
    }

    /**
     * A region that CONTAINS things: it gets an "add" affordance, and an
     * invitation when it is empty.
     */
    container(element, kind) {
        const accepts = element.getAttribute('data-edit-accepts') || '';
        const offer = OFFERS[accepts];
        if (!offer) {
            return;
        }

        const count = Number(element.getAttribute('data-edit-count') || '0');
        const derived = element.getAttribute('data-edit-derived') || '';

        element.classList.add(ROOT_CLASS);
        if (count === 0) {
            element.classList.add(EMPTY_CLASS);
        }

        const bar = document.createElement('div');
        bar.className = 'wy-region__bar';

        const label = element.getAttribute('data-edit-label') || '';
        if (label) {
            const name = document.createElement('span');
            name.className = 'wy-region__name';
            name.textContent = label;
            bar.appendChild(name);
        }

        if (count === 0) {
            const nothing = document.createElement('p');
            nothing.className = 'wy-region__empty';
            nothing.textContent = offer.empty + ' ' + offer.emptyHint;
            bar.appendChild(nothing);
        } else if (derived === 'children') {
            // Even when it is full, say what the list IS. An author who
            // thinks they are arranging a layout will be surprised by what
            // reordering does.
            const note = document.createElement('p');
            note.className = 'wy-region__note';
            note.textContent = 'These are the programme’s own episodes. '
                + 'Dragging one changes its position, which is a stored field.';
            bar.appendChild(note);
        }

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'wy-button wy-button--small ' + AFFORDANCE;
        button.textContent = offer.add;
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (this.hooks.onAdd) {
                this.hooks.onAdd(accepts, element);
            }
        });
        bar.appendChild(button);

        // At the TOP of the region, not the bottom. The region's own content
        // can be a long list, and an affordance below a screenful of
        // episodes is an affordance nobody finds.
        element.insertBefore(bar, element.firstChild);
        this.injected.push(bar);
    }

    /**
     * ONE thing inside a region: selectable, so the inspector can show its
     * settings, and movable.
     *
     * The handle is injected rather than the card being made clickable
     * outright, because the card's own title and description are already
     * `contenteditable` (fields.js) and a click on them must put the caret
     * where it was clicked, not select the card.
     */
    item(element, kind) {
        const id = element.getAttribute('data-edit-item') || '';
        if (!id) {
            return null;
        }

        element.classList.add(ROOT_CLASS, 'wy-item');

        const handle = document.createElement('div');
        handle.className = 'wy-item__handle';

        const select = document.createElement('button');
        select.type = 'button';
        select.className = 'wy-button wy-button--tiny';
        select.textContent = 'Settings';
        select.setAttribute('aria-label', 'Settings for this ' + (element.getAttribute('data-edit-label') || kind));
        select.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            this.select(kind + ':' + id);
            if (this.hooks.onSelect) {
                this.hooks.onSelect(kind, id, element);
            }
        });
        handle.appendChild(select);

        const up = this.mover(element, kind, id, -1, 'Move up');
        const down = this.mover(element, kind, id, 1, 'Move down');
        handle.appendChild(up);
        handle.appendChild(down);

        const hint = document.createElement('span');
        hint.className = 'wy-item__hint';
        hint.textContent = 'drag, or use the arrows';
        handle.appendChild(hint);

        element.insertBefore(handle, element.firstChild);
        this.injected.push(handle);

        return handle;
    }

    mover(element, kind, id, by, label) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'wy-button wy-button--tiny wy-button--quiet';
        button.textContent = by < 0 ? '↑' : '↓';
        button.setAttribute('aria-label', label);
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (this.hooks.onMove) {
                this.hooks.onMove(kind, id, by);
            }
        });

        return button;
    }

    /** Mark one item as the selected one, for the inspector's benefit. */
    select(key) {
        this.selectedKey = key;
        Array.prototype.forEach.call(
            document.querySelectorAll('.wy-item'),
            (element) => {
                const own = (element.getAttribute('data-edit-region') || '')
                    + ':' + (element.getAttribute('data-edit-item') || '');
                element.classList.toggle('wy-item--selected', own === key);
            },
        );
    }

    /**
     * The order the items of one region are currently in, as ids.
     *
     * Read off the PAGE rather than kept in a variable, because the page is
     * what was last rendered by the server and a variable is what the client
     * believes. After a reload they agree; while they disagree the page is
     * right.
     */
    orderOf(kind) {
        const items = document.querySelectorAll('[data-edit-region="' + kind + '"][data-edit-item]');

        return Array.prototype.map.call(items, (element) => element.getAttribute('data-edit-item'));
    }
}
