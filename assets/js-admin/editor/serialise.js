// =============================================================================
// THE CONTRACT: editor document <-> row groups + typed blocks, losslessly.
// =============================================================================
//
// One direction builds a ProseMirror document out of what GET
// /admin/api/pages/{id} returns; the other turns that document back into the
// `rows` and `blocks` arrays POST /admin/api/pages/{id}/save consumes. The
// shapes are the API's, unchanged - the server side of this wave was reusable
// as it stood and was not rebuilt.
//
// This file is where "the serialisation round trip is the contract" lives, and
// it is tested in Node (tests/js/document-model.test.js) with a fixture that
// includes a TWO-COLUMN ROW, because that is the case a per-block editor
// cannot represent at all and is therefore the case worth proving.
//
// No DOM. See the note at the top of schema.js for why that matters.

import { schema, BLOCK_TYPE_TO_NODE, NODE_TO_BLOCK_TYPE } from './schema.js';
import { htmlToProseContent, proseContentToHtml } from './prosehtml.js';

const SLOT_PRIMARY = 'primary';
const SLOT_SECONDARY = 'secondary';
const SLOT_ONWARD = 'onward';

let keySeed = 0;

/**
 * A key for a row or block the editor has just made.
 *
 * The server maps these to the ids it creates and hands the mapping back
 * inside the re-read document (`rowKeys` / `blockKeys`), which is how the
 * next save addresses real rows. The prefix matters: `b`/`r` followed by an id
 * is what the server itself uses for an existing row, so a client key must
 * not be able to collide with one.
 */
export function newKey(prefix) {
    keySeed += 1;

    return prefix + 'new' + keySeed + 'x' + Math.random().toString(36).slice(2, 8);
}

/** For the tests: make the keys predictable. */
export function resetKeys() {
    keySeed = 0;
}

// =============================================================================
// API payload -> document
// =============================================================================

/**
 * @param {object} data the body of GET /admin/api/pages/{id}
 * @returns {import('prosemirror-model').Node} a `doc`
 */
export function documentFromApi(data) {
    const isArticle = (data.document && data.document.type) === 'article';
    const blocks = (data.blocks || [])
        .filter((block) => block.editable !== false && BLOCK_TYPE_TO_NODE[block.type])
        .slice()
        .sort((a, b) => (a.position || 0) - (b.position || 0));

    if (!isArticle) {
        // A PROFILE has no rows: its blocks are a flat list and its single
        // onward-journey block is one more block, told apart by its slot
        // rather than by a column of its own.
        // An empty page stays empty; see the note on `doc` in schema.js.
        return schema.nodes.doc.create(null, blocks.map(blockNode));
    }

    // An ARTICLE is ordered rows, each with a primary (wide) and a secondary
    // (narrow) column.
    const rows = (data.rows || []).slice().sort((a, b) => (a.position || 0) - (b.position || 0));
    const byRow = new Map();
    for (const row of rows) {
        byRow.set(row.key, { row, primary: [], secondary: [] });
    }

    for (const block of blocks) {
        let bucket = block.rowKey !== null && byRow.has(block.rowKey)
            ? byRow.get(block.rowKey)
            : null;

        if (bucket === null) {
            // A block whose row has gone. The server does the same thing -
            // puts it in the first row, making one if there is none - so that
            // an editor can add a paragraph without first learning that an
            // article is rows.
            if (byRow.size === 0) {
                const key = newKey('r');
                byRow.set(key, { row: { key, id: null }, primary: [], secondary: [] });
            }
            bucket = byRow.values().next().value;
        }

        (block.slot === SLOT_SECONDARY ? bucket.secondary : bucket.primary).push(blockNode(block));
    }

    const rowNodes = [];
    for (const [key, bucket] of byRow) {
        rowNodes.push(schema.nodes.row_group.create(
            { rowId: bucket.row.id === undefined ? null : bucket.row.id, key },
            [
                schema.nodes.column.create({ slot: SLOT_PRIMARY }, bucket.primary),
                schema.nodes.column.create({ slot: SLOT_SECONDARY }, bucket.secondary),
            ]
        ));
    }

    return schema.nodes.doc.create(null, rowNodes);
}

function blockNode(block) {
    const nodeName = BLOCK_TYPE_TO_NODE[block.type];
    const attrs = {
        blockId: block.id === undefined ? null : block.id,
        key: block.key || newKey('b'),
        slot: normaliseSlot(block.slot),
        payload: block.payload || {},
        html: block.html || '',
    };

    if (nodeName === 'prose') {
        return schema.nodes.prose.create(
            attrs,
            htmlToProseContent((block.payload && block.payload.prose) || '', schema)
        );
    }

    return schema.nodes[nodeName].create(attrs);
}

export function emptyProse(slot) {
    return schema.nodes.prose.create(
        { key: newKey('b'), slot: slot || SLOT_PRIMARY, payload: {}, html: '' },
        [schema.nodes.paragraph.create(null, [])]
    );
}

export function emptyRow() {
    return schema.nodes.row_group.create({ key: newKey('r') }, [
        schema.nodes.column.create({ slot: SLOT_PRIMARY }, [emptyProse(SLOT_PRIMARY)]),
        schema.nodes.column.create({ slot: SLOT_SECONDARY }, []),
    ]);
}

function normaliseSlot(slot) {
    return slot === SLOT_SECONDARY || slot === SLOT_ONWARD ? slot : SLOT_PRIMARY;
}

// =============================================================================
// document -> API payload
// =============================================================================

/**
 * @param {import('prosemirror-model').Node} doc
 * @returns {{rows: object[], blocks: object[]}} the body of the save POST
 */
export function documentToApi(doc) {
    const rows = [];
    const blocks = [];
    let position = 0;

    const pushBlock = (node, rowKey, slot) => {
        const blockType = NODE_TO_BLOCK_TYPE[node.type.name];
        if (!blockType) {
            return;
        }

        const payload = Object.assign({}, node.attrs.payload || {});
        if (blockType === 'prose') {
            // The prose body comes from the DOCUMENT, not from the payload
            // the block was loaded with: the text is edited inside the one
            // editor, so the document is the newer of the two.
            payload.prose = proseContentToHtml(node);
        }

        blocks.push({
            id: node.attrs.blockId,
            key: node.attrs.key || newKey('b'),
            rowKey: rowKey,
            slot: slot,
            type: blockType,
            position: position++,
            payload: payload,
        });
    };

    doc.forEach((child) => {
        if (child.type.name === 'row_group') {
            const key = child.attrs.key || newKey('r');
            rows.push({ id: child.attrs.rowId, key: key });
            child.forEach((column) => {
                const slot = column.attrs.slot === SLOT_SECONDARY ? SLOT_SECONDARY : SLOT_PRIMARY;
                column.forEach((block) => pushBlock(block, key, slot));
            });
            return;
        }

        // A profile's flat block. Its slot is its own attribute, and it has
        // no row.
        pushBlock(child, null, normaliseSlot(child.attrs.slot));
    });

    return { rows, blocks };
}

/**
 * Split a Text block's carried picture and quote out into blocks of their own.
 *
 * ===================== WHY THIS IS A BUTTON AND NOT AUTOMATIC ============
 *
 * Documents already exist whose Text blocks carry a picture and a quote - the
 * vendor model puts them there, as fields of `Prose`. Decomposing those on
 * LOAD would be tidier in one sense and dishonest in another: the public
 * templates render a carried picture FLOATED beside the paragraphs
 * (`1/2@bpw pull--right-spaced@bpw`) and a standalone picture block full
 * width. So decomposing changes what the page looks like - and doing that to
 * somebody's published page because they opened the editor is not a thing an
 * editor should do.
 *
 * So: new pictures and quotes are their own blocks and the Text block no
 * longer offers those fields, while an existing one is split only when
 * somebody asks, having been told what it will do
 * (App\Admin\Editorial\BlockTypes::SPLIT_WARNING).
 *
 * It is DETERMINISTIC, which is what makes it testable: the picture goes
 * immediately after the text, then the quote, in that order, and the text
 * block keeps everything else.
 *
 * @param {import('prosemirror-model').Node} proseNode
 * @returns {{prose: object, extra: object[]}} the rewritten attrs and the new nodes
 */
export function splitCarriedFields(proseNode) {
    const payload = Object.assign({}, proseNode.attrs.payload || {});
    const extra = [];

    if ((payload.image || '') !== '') {
        extra.push(schema.nodes.image_block.create({
            key: newKey('b'),
            slot: proseNode.attrs.slot,
            payload: {
                title: '',
                image: payload.image,
                caption: payload.imageCaption || '',
            },
            html: '',
        }));
    }

    if ((payload.quote || '') !== '') {
        extra.push(schema.nodes.pull_quote_block.create({
            key: newKey('b'),
            slot: proseNode.attrs.slot,
            payload: {
                quote: payload.quote,
                quoteAttribution: payload.quoteAttribution || '',
            },
            html: '',
        }));
    }

    for (const field of ['image', 'imageCaption', 'quote', 'quoteAttribution']) {
        payload[field] = '';
    }

    return { prose: Object.assign({}, proseNode.attrs, { payload }), extra };
}

/** Does this Text block still carry a picture or a quote? */
export function carriesFields(node) {
    if (!node || node.type.name !== 'prose') {
        return false;
    }
    const payload = node.attrs.payload || {};

    return (payload.image || '') !== '' || (payload.quote || '') !== '';
}

/**
 * The same two steps the editor performs on a save, as one function, so the
 * round trip can be asserted in one line.
 *
 * documentFromApi -> documentToApi has to produce the `rows` and `blocks` the
 * API would store and hand back, with every id, key, slot, position, type and
 * payload field preserved. Where it does not, the editor loses somebody's work
 * on save, silently, which is the worst failure an editor has.
 */
export function roundTrip(data) {
    return documentToApi(documentFromApi(data));
}
