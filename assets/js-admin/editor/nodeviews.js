// =============================================================================
// Node views: how a block looks inside the one editor.
// =============================================================================
//
// THE RULE THIS FILE KEEPS: there is no block markup in it.
//
// A block's appearance is `node.attrs.html` - the markup the PUBLIC Twig
// template emits for that block, rendered by the server and sent with the
// document (App\Admin\Controller\Api\EditorApiController::read) or fetched
// from POST /admin/api/blocks/render when a setting changes. The node view
// puts that string in the page and gets out of the way. So a change to a
// block's template changes what the editor shows in the same commit, and the
// drift that was the reported bug cannot happen.
//
// The only markup here is scaffolding the editor needs and the page does not:
// the row and column wrappers, whose CLASS STRINGS are read off the
// `data-edit-region="body"` element that the article template wrote them onto
// (see templates/articles/show.html.twig), so even those come from the
// template rather than from here.
//
// Anything this file does to the DOM happens in the browser, after the page
// has been served, so none of it can affect the structural-identity check -
// that compares what the SERVER sent.

import { NodeSelection } from 'prosemirror-state';

/** The element inside a prose block's markup that holds its words. */
const PROSE_BODY_SELECTOR = '.text--prose';

function fromHtml(html) {
    const holder = document.createElement('div');
    holder.innerHTML = String(html || '').trim();

    return holder.firstElementChild;
}

/**
 * The seven atom blocks: a picture, a table, a list of links, questions,
 * promotions, galleries, clips.
 *
 * Selectable as a unit, not editable inside, settings in the inspector -
 * still a node in the one document, so Backspace from the block below selects
 * it, undo puts it back and dragging it is a move within one tree.
 */
export function atomNodeView(node, view, getPos) {
    const dom = document.createElement('div');
    dom.className = 'wy-atom';
    dom.setAttribute('data-wy-block', node.type.name);
    dom.contentEditable = 'false';

    const paint = (current) => {
        dom.innerHTML = '';
        const rendered = fromHtml(current.attrs.html);
        if (rendered) {
            dom.appendChild(rendered);
        } else {
            // No markup yet: a block just added, or one whose every
            // referenced programme has been deleted - which is exactly what
            // the public page does with it too (BlockFactory drops it).
            const placeholder = document.createElement('div');
            placeholder.className = 'wy-atom__empty';
            placeholder.textContent = 'Nothing to show yet. Its settings are on the right.';
            dom.appendChild(placeholder);
        }
    };

    paint(node);

    dom.addEventListener('mousedown', (event) => {
        // Select the block rather than letting the click land inside markup
        // that is not editable anyway.
        event.preventDefault();
        const pos = getPos();
        if (typeof pos === 'number') {
            view.dispatch(view.state.tr.setSelection(NodeSelection.create(view.state.doc, pos)));
            view.focus();
        }
    });

    return {
        dom,
        // An atom has no editable content, so no contentDOM.
        update(updated) {
            if (updated.type !== node.type) {
                return false;
            }
            if (updated.attrs.html !== node.attrs.html) {
                paint(updated);
            }
            node = updated;

            return true;
        },
        selectNode() {
            dom.classList.add('wy-atom--selected');
        },
        deselectNode() {
            dom.classList.remove('wy-atom--selected');
        },
        stopEvent() {
            return false;
        },
        ignoreMutation() {
            // The markup inside is the server's and ProseMirror does not own
            // it; a mutation in there is not a document change.
            return true;
        },
    };
}

/**
 * A prose block: the server's own wrapper, with its words made editable.
 *
 * The trick, and it is the thing that makes "the editor shows the real
 * template" true for the one block type that has editable text:
 *
 *   * the wrapper is the block's rendered markup, classes and all;
 *   * the `.text--prose` element inside it becomes the contentDOM, emptied,
 *     so ProseMirror renders the paragraphs into the real container;
 *   * anything the prose template puts INSIDE `.text--prose` that is not a
 *     paragraph, a heading or a list is lifted out first and re-attached
 *     after the editable region, not editable, so it is still visible and
 *     still the template's rendering of it.
 *
 * ===================== A KNOWN GAP, AND WHY IT IS LEFT OPEN ==============
 *
 * That last bullet is for CARRIED MEDIA. The vendor domain object
 * `App\ExternalApi\Isite\Domain\ContentBlock\Prose` takes a picture, a
 * caption, a quote, an attribution and a clip as FIELDS OF THE TEXT BLOCK,
 * and `prose.html.twig` renders them in one floated div among the paragraphs.
 * A block carrying one of those renders it here and it is INERT: it looks
 * exactly like a standalone picture or pull quote block and does not respond
 * to a click.
 *
 * No document in this application carries any, because the ones that did were
 * converted to standalone `image` and `pullQuote` blocks, and the editor does
 * not offer those fields on a Text block any more - a picture is an `image`
 * block and a quote is a `pullQuote` block. So this is UI for a state that
 * does not currently occur, and building the affordance for it would be
 * building for nothing.
 *
 * But THE STORAGE STILL PERMITS IT - the vendor object has the fields, the
 * payload normaliser still accepts them, and the form screens still edit
 * them - so an import, a hand-run UPDATE or someone using the form screens
 * can produce one, and when they do it will be visible and unclickable. The
 * fix, if it is ever needed, is to mark each lifted piece selectable (the
 * payload says which fields are set, and `prose.html.twig` renders them in
 * the order clip, picture, quote, so the mapping from a rendered piece to its
 * field is exact rather than a guess) and to show that piece in the
 * inspector with the split action worded for it.
 */
export function proseNodeView(node) {
    let dom;
    let contentDOM;
    let extras = null;

    const build = (current) => {
        const rendered = fromHtml(current.attrs.html);
        const root = rendered || document.createElement('div');

        let body = rendered ? root.querySelector(PROSE_BODY_SELECTOR) : null;
        if (!body) {
            body = document.createElement('div');
            body.className = 'text--prose';
            root.appendChild(body);
        }

        const lifted = [];
        Array.prototype.slice.call(body.children).forEach((child) => {
            const tag = child.tagName.toLowerCase();
            if (['p', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol'].indexOf(tag) === -1) {
                lifted.push(child);
            }
        });

        body.innerHTML = '';

        root.classList.add('wy-prose');
        root.setAttribute('data-wy-block', 'prose');

        if (lifted.length) {
            const aside = document.createElement('div');
            aside.className = 'wy-prose__extras';
            aside.contentEditable = 'false';
            lifted.forEach((child) => aside.appendChild(child));
            body.parentNode.insertBefore(aside, body.nextSibling);
            extras = aside;
        } else {
            extras = null;
        }

        dom = root;
        contentDOM = body;
    };

    build(node);

    return {
        get dom() {
            return dom;
        },
        get contentDOM() {
            return contentDOM;
        },
        update(updated) {
            if (updated.type !== node.type) {
                return false;
            }
            // Only the SETTINGS change the wrapper. The words are the
            // contentDOM and ProseMirror is already keeping them; rebuilding
            // on every keystroke would throw the cursor away.
            if (updated.attrs.html !== node.attrs.html) {
                return false;
            }
            node = updated;

            return true;
        },
        // The aside is a sibling of contentDOM and ProseMirror holds no
        // document positions in it, so an event or a mutation there is not an
        // edit and must not be treated as one.
        stopEvent(event) {
            return Boolean(extras && event.target && extras.contains(event.target));
        },
        ignoreMutation(mutation) {
            return Boolean(extras && extras.contains(mutation.target));
        },
    };
}

/**
 * A row: two columns, in one tree.
 *
 * `display: contents` on the wrapper (see `.wy-row` in
 * src/Admin/Css/_wysiwyg.scss) is what makes this possible. In the published
 * markup the two columns are SIBLINGS inside `.grid-wrapper`, not nested, and
 * a node view has to have a single root element - so the root is there for
 * ProseMirror's sake and taken out of the layout for the browser's, and the
 * two columns land exactly where the template puts them.
 */
export function rowNodeView() {
    const dom = document.createElement('div');
    dom.className = 'wy-row';

    return { dom, contentDOM: dom };
}

/**
 * A column.
 *
 * The class strings come from `layout`, which the surface read off the
 * `data-edit-region="body"` attributes that templates/articles/show.html.twig
 * wrote - so the grid classes a column the editor CREATES gets are the grid
 * classes the template would have given it.
 */
export function columnNodeView(layout) {
    return function (node, view, getPos) {
        const secondary = node.attrs.slot === 'secondary';
        const dom = document.createElement('div');
        let contentDOM;

        if (secondary) {
            dom.className = layout.secondaryClass;
            contentDOM = dom;
        } else {
            // A primary column is TWO elements in the template: the grid cell
            // and a box inside it. The blocks go in the box.
            const box = document.createElement('div');
            box.className = layout.primaryClass;
            dom.appendChild(box);
            contentDOM = box;
        }

        dom.setAttribute('data-wy-slot', node.attrs.slot);

        const paintWidth = (current, pos) => {
            if (secondary) {
                return;
            }
            // The template narrows the main column only when the side column
            // has something in it. Same rule, same two class strings.
            let wide = false;
            if (typeof pos === 'number') {
                const row = view.state.doc.resolve(pos).parent;
                if (row && row.type.name === 'row_group' && row.childCount === 2) {
                    wide = row.child(1).childCount > 0;
                }
            }
            const wanted = wide ? layout.rowClassWide : layout.rowClass;
            if (dom.className !== wanted) {
                dom.className = wanted;
            }
        };

        const paintEmpty = (current) => {
            if (current.childCount === 0) {
                dom.classList.add('wy-column--empty');
                dom.setAttribute(
                    'data-wy-empty',
                    secondary ? 'Side column - drop a block here' : 'Nothing here yet'
                );
            } else {
                dom.classList.remove('wy-column--empty');
                dom.removeAttribute('data-wy-empty');
            }
        };

        paintWidth(node, typeof getPos === 'function' ? getPos() : null);
        paintEmpty(node);

        return {
            dom,
            contentDOM,
            update(updated) {
                if (updated.type !== node.type || updated.attrs.slot !== node.attrs.slot) {
                    return false;
                }
                node = updated;
                paintWidth(updated, typeof getPos === 'function' ? getPos() : null);
                paintEmpty(updated);

                return true;
            },
        };
    };
}

/**
 * The map ProseMirror wants: node name -> factory.
 *
 * @param {{rowClass: string, rowClassWide: string, primaryClass: string, secondaryClass: string}} layout
 */
export function nodeViews(layout) {
    const views = {
        prose: (node) => proseNodeView(node),
        row_group: () => rowNodeView(),
        column: columnNodeView(layout),
    };

    for (const name of [
        'pull_quote_block', 'image_block', 'links_block', 'faq_block', 'table_block',
        'promotions_block', 'galleries_block', 'clips_block',
    ]) {
        views[name] = (node, view, getPos) => atomNodeView(node, view, getPos);
    }

    return views;
}
