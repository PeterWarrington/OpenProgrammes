// =============================================================================
// ONE document model whose node types ARE the block types.
// =============================================================================
//
// This file is the whole of correction 1. The editor that was here before
// mounted a separate control per block, which meant Enter at the end of a
// paragraph did not make the next block, Backspace at the start of one did not
// merge it into the one above, a selection could not span two blocks and undo
// was per-block. It read as a stack of form fields in a rich-text costume.
//
// The fix is not a better set of controls. It is that there is ONE
// ProseMirror document, and the thirteen content-block types are node types
// in its schema - so Enter, Backspace, selection, copy, paste and undo are
// ProseMirror's, operating over the whole page, and "reorder a block" is a
// move within one tree rather than a swap in a JavaScript array.
//
//   doc        ->  (row_group | block)*
//   row_group  ->  column column          an article's row: TWO CONTENT HOLES,
//                                         so a two-column row is a node in
//                                         the same tree and not a separate
//                                         editing context
//   column     ->  block*                 primary (main) or secondary (side)
//   prose      ->  prose_content+         TEXT-BEARING, so typing and
//                                         selection flow through it
//   the other seven  ->  atoms            selectable as a unit, settings in
//                                         the inspector, rendered by the
//                                         server's own templates through a
//                                         node view - still inside the one
//                                         editor, never a separate form
//
// A profile has no rows, so its blocks sit directly in `doc` and carry their
// slot (`primary` or `onward`) as an attribute. An article's blocks take their
// slot from the column they are in. Both shapes are the same schema, which is
// what lets one editor serve both.
//
// ===================== THE FIVE DEAD TYPES ===============================
//
// Quiz, Telescope, Touchcast, ThirdParty and InteractiveActivity are NOT node
// types here, for the same reason App\Admin\Editorial\BlockTypes does not list
// them: each is an embed of an external service that has nothing to point at
// in this application. They stay unoffered.
//
// ===================== NO DOM ============================================
//
// Nothing in this file, in prosehtml.js or in serialise.js touches a DOM.
// `toDOM` returns ProseMirror's array specs, which are plain data. That is
// deliberate: it is what lets the document model - the round trip, and the
// Enter/Backspace rules - be tested in Node, with no browser and no jsdom.
// The node views, which do need a DOM, are in nodeviews.js and are not
// imported from here.

import { Schema } from 'prosemirror-model';

/** The eight atom block types: a kind of block, not a paragraph of text. */
export const ATOM_TYPES = {
    // A PULL QUOTE IS A BLOCK, not a field of the text block above it.
    //
    // The vendor domain model has no standalone quote: a quote is two fields
    // of `Prose`. That is not ours to change, so the mapping happens at the
    // storage boundary instead - `admin_document_block.block_type` is this
    // application's own column, `pullQuote` goes in it, and
    // App\Admin\Editorial\BlockFactory builds the vendor Prose object with
    // nothing in it but the quote. The existing presenter renders it
    // unchanged. Here it is simply one more atom.
    pullQuote: 'pull_quote_block',
    image: 'image_block',
    links: 'links_block',
    faq: 'faq_block',
    table: 'table_block',
    promotions: 'promotions_block',
    galleries: 'galleries_block',
    clips: 'clips_block',
};

/** node name -> the `block_type` column's value. The inverse of ATOM_TYPES. */
export const NODE_TO_BLOCK_TYPE = Object.assign(
    { prose: 'prose' },
    ...Object.entries(ATOM_TYPES).map(([blockType, node]) => ({ [node]: blockType }))
);

export const BLOCK_TYPE_TO_NODE = Object.assign({ prose: 'prose' }, ATOM_TYPES);

// Attributes every block node carries, whatever its type.
//
//   blockId   the admin_document_block row id, or null for one just made
//   key       the client-invented key the save maps to an id; see the
//             `rowKeys`/`blockKeys` mapping the JSON API returns
//   slot      primary | secondary | onward
//
// `html` is the block's markup AS THE PUBLIC TEMPLATE RENDERS IT, fetched from
// the server. It is an attribute rather than something the node view works
// out, because the node view must not know what a block looks like - that
// knowledge belongs to the Twig templates and nowhere else.
const blockAttrs = () => ({
    blockId: { default: null },
    key: { default: null },
    slot: { default: 'primary' },
    payload: { default: {} },
    html: { default: '' },
});

const atomSpec = (blockType) => ({
    group: 'block',
    atom: true,
    selectable: true,
    isolating: true,
    attrs: blockAttrs(),
    // The placeholder element the node view replaces. It is never what a
    // reader sees: the node view puts the server's markup in its place, and
    // serialise.js never goes through toDOM.
    toDOM: (node) => ['div', { 'data-wy-block': blockType, class: 'wy-atom' }],
    parseDOM: [{ tag: `div[data-wy-block="${blockType}"]` }],
});

const nodes = {
    // `*`, NOT `+`. A page with nothing on it yet must round-trip as a page
    // with nothing on it: requiring at least one child would make
    // documentFromApi() invent an empty text block, and the next save would
    // store it - so opening an empty page and closing it again would add a
    // block nobody asked for. The editor offers "Add a block" instead, which
    // is a thing somebody did rather than a thing that happened.
    doc: { content: '(row_group | block)*' },

    row_group: {
        content: 'column column',
        attrs: { rowId: { default: null }, key: { default: null } },
        toDOM: () => ['div', { class: 'wy-row' }, 0],
        parseDOM: [{ tag: 'div.wy-row' }],
    },

    column: {
        content: 'block*',
        attrs: { slot: { default: 'primary' } },
        // `isolating` keeps Backspace at the start of a column from reaching
        // into the column before it, which would merge the two columns of a
        // row into one and silently destroy the layout.
        isolating: true,
        toDOM: (node) => ['div', { class: 'wy-column', 'data-wy-slot': node.attrs.slot }, 0],
        // BOTH SHAPES, AND `data-wy-slot` FIRST, because `toDOM` is NOT what
        // a column looks like in this editor. `columnNodeView()` renders the
        // template's own grid classes instead - `<div data-wy-slot="primary"
        // class="grid">` - so there is no `wy-column` class on the page at
        // all, and a rule that only matched one would match nothing.
        //
        // That mattered far more than a parse rule usually does. ProseMirror
        // re-reads the DOM whenever the browser mutates the editable in a way
        // it cannot map, and typing the FIRST character into an empty
        // paragraph is exactly that: the browser replaces the trailing <br>
        // with a text node. The re-parse found no columns, so the schema's
        // `doc: (row_group | block)*` took the blocks on their own - and the
        // character the author had just typed appeared in a NEW BLOCK IN THE
        // SIDE COLUMN. Every first keystroke in a new text block, on every
        // article. It took a browser to see it; the model tests pass either
        // way, because the model was never wrong.
        parseDOM: [
            {
                tag: 'div[data-wy-slot]',
                getAttrs: (dom) => ({ slot: dom.getAttribute('data-wy-slot') || 'primary' }),
            },
            { tag: 'div.wy-column' },
        ],
    },

    // ---- the text-bearing block ----------------------------------------
    prose: {
        content: 'prose_content+',
        group: 'block',
        attrs: blockAttrs(),
        toDOM: () => ['div', { 'data-wy-block': 'prose', class: 'wy-prose' }, 0],
        parseDOM: [{ tag: 'div[data-wy-block="prose"]' }],
    },

    paragraph: {
        content: 'inline*',
        group: 'prose_content',
        toDOM: () => ['p', 0],
        parseDOM: [{ tag: 'p' }],
    },

    heading: {
        content: 'inline*',
        group: 'prose_content',
        attrs: { level: { default: 2 } },
        defining: true,
        toDOM: (node) => ['h' + node.attrs.level, 0],
        parseDOM: [2, 3, 4, 5, 6].map((level) => ({ tag: 'h' + level, attrs: { level } })),
    },

    bullet_list: {
        content: 'list_item+',
        group: 'prose_content',
        toDOM: () => ['ul', 0],
        parseDOM: [{ tag: 'ul' }],
    },

    ordered_list: {
        content: 'list_item+',
        group: 'prose_content',
        toDOM: () => ['ol', 0],
        parseDOM: [{ tag: 'ol' }],
    },

    list_item: {
        content: 'paragraph+',
        defining: true,
        toDOM: () => ['li', 0],
        parseDOM: [{ tag: 'li' }],
    },

    text: { group: 'inline' },

    hard_break: {
        inline: true,
        group: 'inline',
        selectable: false,
        toDOM: () => ['br'],
        parseDOM: [{ tag: 'br' }],
    },
};

for (const [blockType, nodeName] of Object.entries(ATOM_TYPES)) {
    nodes[nodeName] = atomSpec(blockType);
}

// The three marks are exactly the three inline tags App\Admin\Editorial
// \HtmlSanitiser keeps. `b` and `i` are not marks: the sanitiser RENAMES them
// to strong and em, because execCommand emitted one in Chromium and the other
// in Firefox and unwrapping either would lose the emphasis.
const marks = {
    strong: {
        toDOM: () => ['strong', 0],
        parseDOM: [{ tag: 'strong' }, { tag: 'b' }, { style: 'font-weight=bold' }],
    },
    em: {
        toDOM: () => ['em', 0],
        parseDOM: [{ tag: 'em' }, { tag: 'i' }, { style: 'font-style=italic' }],
    },
    link: {
        attrs: { href: {} },
        inclusive: false,
        toDOM: (mark) => ['a', { href: mark.attrs.href }, 0],
        parseDOM: [{ tag: 'a[href]', getAttrs: (dom) => ({ href: dom.getAttribute('href') }) }],
    },
};

export const schema = new Schema({ nodes, marks });

export function isAtomNode(node) {
    return Boolean(node && NODE_TO_BLOCK_TYPE[node.type.name] && node.type.name !== 'prose');
}

export function isBlockNode(node) {
    return Boolean(node && NODE_TO_BLOCK_TYPE[node.type.name]);
}
