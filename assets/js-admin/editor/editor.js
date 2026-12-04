// =============================================================================
// The ONE editor.
// =============================================================================
//
// One EditorView over one document, mounted on the `data-edit-region="body"`
// element of the real page. Not one editor per block - that was the thing
// wrong with what was here before, and everything about this file follows from
// fixing it: one selection, one history, one clipboard, and "move a block" is
// a transform of one tree.

import { EditorState, NodeSelection, TextSelection } from 'prosemirror-state';
import { EditorView } from 'prosemirror-view';
import { history } from 'prosemirror-history';
import { keymap } from 'prosemirror-keymap';
import { baseKeymap, toggleMark } from 'prosemirror-commands';
import { DOMParser as PmDOMParser } from 'prosemirror-model';
import { wrapInList } from 'prosemirror-schema-list';
import { schema, BLOCK_TYPE_TO_NODE, NODE_TO_BLOCK_TYPE } from './schema.js';
import {
    carriesFields,
    documentFromApi,
    documentToApi,
    emptyProse,
    emptyRow,
    newKey,
    splitCarriedFields,
} from './serialise.js';
import { editorKeymap } from './keys.js';
import { nodeViews } from './nodeviews.js';

/** The layout class strings, read off the page the template rendered. */
export function readLayout(region) {
    const fallback = {
        rowClass: 'grid',
        rowClassWide: 'grid 7/12@bpw2 7/12@bpe',
        primaryClass: 'br-box-page prog-box',
        secondaryClass: 'grid 5/12@bpw2 5/12@bpe',
    };

    if (!region) {
        return fallback;
    }

    // These attributes are written by templates/articles/show.html.twig,
    // beside the markup they describe. Reading them rather than hard-coding
    // the classes is what keeps the editor's idea of a row and the template's
    // idea of a row the same thing. The fallbacks above are for a profile,
    // which has no rows at all, and for the moment before a template has been
    // given the attributes.
    return {
        rowClass: region.getAttribute('data-edit-row-class') || fallback.rowClass,
        rowClassWide: region.getAttribute('data-edit-row-class-wide') || fallback.rowClassWide,
        primaryClass: region.getAttribute('data-edit-primary-class') || fallback.primaryClass,
        secondaryClass: region.getAttribute('data-edit-secondary-class') || fallback.secondaryClass,
    };
}

/**
 * WHERE A NEW ROW GOES: the end of the document.
 *
 * For a document with NOTHING in it that is position 0, and that is the case
 * this is a named function for. `doc` is `(row_group | block)*` - a `*`, not a
 * `+` - precisely so that an empty page round-trips as empty rather than
 * gaining a text block nobody asked for, which means "no rows and no blocks"
 * is a legal, reachable and now the USUAL starting state: the seed ships no
 * pages at all, so every article anybody makes begins here.
 *
 * @param {import('prosemirror-model').Node} doc
 * @returns {number}
 */
export function rowInsertPosition(doc) {
    return doc.content.size;
}

/**
 * Which column slot the position `pos` is inside.
 *
 * @param {import('prosemirror-model').Node} doc
 * @param {number} pos
 * @returns {string}
 */
export function slotAtPos(doc, pos) {
    const $pos = doc.resolve(pos);
    for (let depth = $pos.depth; depth > 0; depth--) {
        if ($pos.node(depth).type.name === 'column') {
            return $pos.node(depth).attrs.slot;
        }
    }
    const node = doc.nodeAt(pos);

    return node ? node.attrs.slot || 'primary' : 'primary';
}

/**
 * WHERE A NEW BLOCK GOES, decided from the document and the selection alone.
 *
 * Separated from insertBlock() so that it can be asserted in node with no
 * DOM and no EditorView - see tests/js/document-model.test.js. The four cases
 * are:
 *
 *   something selected    immediately after it, in its own column
 *   nothing selected,
 *   rows exist            the end of the last primary column
 *   nothing selected,
 *   an empty ARTICLE      `needsRow`: an article holds its blocks inside a
 *                         column, so a row has to exist first. The caller
 *                         makes one at `at` and asks again.
 *   nothing selected,
 *   an empty PROFILE      position 0. A profile has no rows: its blocks sit
 *                         directly in `doc` with a slot attribute, so the end
 *                         of an empty document IS the place.
 *
 * @param {import('prosemirror-model').Node} doc
 * @param {{pos: number, node: object}|null} selected
 * @param {boolean} isArticle
 * @returns {{at: number, slot: string, needsRow: boolean}}
 */
export function blockInsertTarget(doc, selected, isArticle) {
    if (selected !== null && selected !== undefined) {
        return {
            at: selected.pos + selected.node.nodeSize,
            slot: slotAtPos(doc, selected.pos),
            needsRow: false,
        };
    }

    let lastColumn = null;
    doc.descendants((node, pos) => {
        if (node.type.name === 'column' && node.attrs.slot === 'primary') {
            lastColumn = { node, pos };
        }
    });

    if (lastColumn !== null) {
        return {
            at: lastColumn.pos + lastColumn.node.nodeSize - 1,
            slot: 'primary',
            needsRow: false,
        };
    }

    return {
        at: rowInsertPosition(doc),
        slot: 'primary',
        needsRow: Boolean(isArticle),
    };
}

export class DocumentEditor {
    /**
     * @param {HTMLElement} region the `data-edit-region="body"` element
     * @param {object} data the body of GET /admin/api/pages/{id}
     * @param {{onChange: Function, onSelection: Function, renderBlock: Function}} hooks
     */
    constructor(region, data, hooks) {
        this.region = region;
        this.data = data;
        this.hooks = hooks || {};
        this.layout = readLayout(region);
        this.isArticle = (data.document && data.document.type) === 'article';
        this.dirty = false;

        const state = EditorState.create({
            doc: documentFromApi(data),
            schema,
            plugins: [
                history(),
                keymap(editorKeymap()),
                keymap(baseKeymap),
            ],
        });

        region.classList.add('wy-doc');
        region.innerHTML = '';

        // `{ mount: region }`, NOT `new EditorView(region, ...)`.
        //
        // Passing an element makes ProseMirror APPEND its own editable <div>
        // inside it, which puts an extra element between `.grid-wrapper` and
        // the `.grid` cells. The ds2013 grid is a negative-margin system that
        // requires the cells to be DIRECT children of the wrapper, so that
        // one extra div silently removed the page's gutters: the content
        // stopped lining up with the masthead above it and the side column
        // lost its right-hand gutter. `mount` makes the region ITSELF the
        // editable element, so the published DOM shape is kept exactly.
        this.view = new EditorView({ mount: region }, {
            state,
            nodeViews: nodeViews(this.layout),
            // The CLIPBOARD comes in through ProseMirror's own DOM parser,
            // which is the right tool for whatever a browser hands over on a
            // paste. The hand-written parser in prosehtml.js is for STORED
            // payloads, where the tag set is closed and the job has to work
            // in Node so the round trip can be tested.
            clipboardParser: PmDOMParser.fromSchema(schema),
            dispatchTransaction: (transaction) => {
                const next = this.view.state.apply(transaction);
                this.view.updateState(next);

                if (transaction.docChanged) {
                    this.dirty = true;
                    if (this.hooks.onChange) {
                        this.hooks.onChange(this);
                    }
                }
                if (this.hooks.onSelection) {
                    this.hooks.onSelection(this.selected());
                }
            },
        });

        if (this.hooks.onSelection) {
            this.hooks.onSelection(this.selected());
        }
    }

    destroy() {
        this.view.destroy();
    }

    /**
     * What is selected, described for the inspector: the innermost BLOCK the
     * selection is in, whether that is because the block itself is selected
     * or because the cursor is inside its text.
     *
     * @returns {{pos: number, node: object, blockType: string}|null}
     */
    selected() {
        const selection = this.view.state.selection;

        if (selection instanceof NodeSelection && NODE_TO_BLOCK_TYPE[selection.node.type.name]) {
            return {
                pos: selection.from,
                node: selection.node,
                blockType: NODE_TO_BLOCK_TYPE[selection.node.type.name],
            };
        }

        const $from = selection.$from;
        for (let depth = $from.depth; depth >= 0; depth--) {
            const node = $from.node(depth);
            if (NODE_TO_BLOCK_TYPE[node.type.name]) {
                return {
                    pos: $from.before(depth),
                    node: node,
                    blockType: NODE_TO_BLOCK_TYPE[node.type.name],
                };
            }
        }

        return null;
    }

    /** The whole document, in the shape the save POST wants. */
    payload() {
        return documentToApi(this.view.state.doc);
    }

    /**
     * Replace the document with what the server stored.
     *
     * Called after every save, which is what makes the round trip honest:
     * whatever the sanitiser removed is gone from the screen immediately
     * rather than appearing to have been kept until a reload.
     */
    replaceWith(data) {
        this.data = data;
        const state = EditorState.create({
            doc: documentFromApi(data),
            schema,
            plugins: this.view.state.plugins,
        });
        this.view.updateState(state);
        this.dirty = false;
    }

    /** Change one setting on the selected block, and re-render it. */
    setAttrs(attrs) {
        const selected = this.selected();
        if (selected === null) {
            return Promise.resolve();
        }

        const payload = Object.assign({}, selected.node.attrs.payload || {}, attrs);
        const pos = selected.pos;

        this.view.dispatch(this.view.state.tr.setNodeMarkup(
            pos,
            null,
            Object.assign({}, selected.node.attrs, { payload })
        ));

        // The server renders the block. Nothing here knows what one looks
        // like, and nothing here is allowed to.
        if (!this.hooks.renderBlock) {
            return Promise.resolve();
        }

        return this.hooks.renderBlock(selected.blockType, payload, this.slotAt(pos))
            .then((answer) => {
                const node = this.view.state.doc.nodeAt(pos);
                if (!node || !NODE_TO_BLOCK_TYPE[node.type.name]) {
                    return;
                }
                this.view.dispatch(this.view.state.tr.setNodeMarkup(
                    pos,
                    null,
                    Object.assign({}, node.attrs, {
                        payload: answer.payload || payload,
                        html: answer.html || '',
                    })
                ));
            });
    }

    slotAt(pos) {
        return slotAtPos(this.view.state.doc, pos);
    }

    /** Put a new block of `blockType` after whatever is selected. */
    insertBlock(blockType) {
        const nodeName = BLOCK_TYPE_TO_NODE[blockType];
        if (!nodeName) {
            return Promise.resolve();
        }

        const state = this.view.state;
        const target = blockInsertTarget(state.doc, this.selected(), this.isArticle);

        if (target.needsRow) {
            // An article with no rows yet: make one, then ask again. An
            // article holds its blocks inside a column, so there has to be a
            // column; a profile does not and never takes this branch.
            this.view.dispatch(state.tr.insert(target.at, emptyRow()));

            return this.insertBlock(blockType);
        }

        const at = target.at;
        const slot = target.slot;

        const node = nodeName === 'prose'
            ? emptyProse(slot)
            : schema.nodes[nodeName].create({ key: newKey('b'), slot, payload: {}, html: '' });

        const tr = state.tr.insert(at, node);
        if (nodeName === 'prose') {
            tr.setSelection(TextSelection.near(tr.doc.resolve(at + 2)));
        } else {
            tr.setSelection(NodeSelection.create(tr.doc, at));
        }
        this.view.dispatch(tr.scrollIntoView());
        this.view.focus();

        if (nodeName !== 'prose') {
            return this.setAttrs({});
        }

        return Promise.resolve();
    }

    /** A new row, at the end. Articles only; a profile has no rows. */
    addRow() {
        if (!this.isArticle) {
            return;
        }
        const state = this.view.state;
        const at = rowInsertPosition(state.doc);
        const tr = state.tr.insert(at, emptyRow());
        tr.setSelection(TextSelection.near(tr.doc.resolve(at + 3)));
        this.view.dispatch(tr.scrollIntoView());
        this.view.focus();
    }

    /**
     * Move the selected block up or down WITHIN ITS COLUMN.
     *
     * One tree, so this is a delete and an insert in one transaction and one
     * undo step - not a swap in an array that the next save has to be told
     * about.
     */
    move(direction) {
        const selected = this.selected();
        if (selected === null) {
            return;
        }

        const state = this.view.state;
        const $pos = state.doc.resolve(selected.pos);
        const parent = $pos.parent;
        const index = $pos.index();
        const target = index + (direction < 0 ? -1 : 1);

        if (target < 0 || target >= parent.childCount) {
            return;
        }

        const node = selected.node;
        const tr = state.tr;
        tr.delete(selected.pos, selected.pos + node.nodeSize);

        // Where the block lands, measured over the siblings that remain
        // after it has been taken out - which is why the list is rebuilt
        // rather than offsets being adjusted.
        let insertAt = $pos.start();
        const order = [];
        parent.forEach((child, offset, childIndex) => {
            if (childIndex !== index) {
                order.push(child);
            }
        });
        for (let i = 0; i < target && i < order.length; i++) {
            insertAt += order[i].nodeSize;
        }

        tr.insert(insertAt, node);
        tr.setSelection(NodeSelection.create(tr.doc, insertAt));
        this.view.dispatch(tr.scrollIntoView());
    }

    /** Move the selected block to the other column of its row. */
    moveToColumn(slot) {
        const selected = this.selected();
        if (selected === null || !this.isArticle) {
            return;
        }

        const state = this.view.state;
        const $pos = state.doc.resolve(selected.pos);
        let rowDepth = null;
        for (let depth = $pos.depth; depth > 0; depth--) {
            if ($pos.node(depth).type.name === 'row_group') {
                rowDepth = depth;
                break;
            }
        }
        if (rowDepth === null) {
            return;
        }

        const row = $pos.node(rowDepth);
        const rowStart = $pos.before(rowDepth) + 1;
        const wanted = slot === 'secondary' ? 1 : 0;
        if (row.child(wanted).attrs.slot !== slot && row.childCount === 2) {
            return;
        }

        let columnStart = rowStart;
        for (let i = 0; i < wanted; i++) {
            columnStart += row.child(i).nodeSize;
        }

        const node = selected.node;
        const tr = state.tr;
        tr.delete(selected.pos, selected.pos + node.nodeSize);
        const at = tr.mapping.map(columnStart + row.child(wanted).nodeSize - 1);
        tr.insert(at, node.type.create(Object.assign({}, node.attrs, { slot }), node.content));
        this.view.dispatch(tr.scrollIntoView());
    }

    /** Does the selected Text block still carry a picture or a quote? */
    selectedCarriesFields() {
        const selected = this.selected();

        return selected !== null && carriesFields(selected.node);
    }

    /**
     * Split the selected Text block's carried picture and quote into blocks of
     * their own, and re-render all three from the server.
     *
     * Deterministic: the picture lands immediately after the text, then the
     * quote. See splitCarriedFields() for why this is a thing somebody does
     * rather than a thing that happens on load.
     */
    splitSelected() {
        const selected = this.selected();
        if (selected === null || !carriesFields(selected.node)) {
            return Promise.resolve();
        }

        const { prose, extra } = splitCarriedFields(selected.node);
        const pos = selected.pos;
        const node = selected.node;

        const tr = this.view.state.tr;
        tr.setNodeMarkup(pos, null, prose);
        tr.insert(pos + node.nodeSize, extra);
        this.view.dispatch(tr);

        // Each of the three has changed what it looks like, and only the
        // server knows what any of them looks like.
        const positions = [pos];
        let at = pos + node.nodeSize;
        for (const added of extra) {
            positions.push(at);
            at += added.nodeSize;
        }

        return Promise.all(positions.map((each) => this.renderAt(each)));
    }

    /** Re-ask the server for one block's markup and put it in the node. */
    renderAt(pos) {
        const node = this.view.state.doc.nodeAt(pos);
        if (!node || !NODE_TO_BLOCK_TYPE[node.type.name] || !this.hooks.renderBlock) {
            return Promise.resolve();
        }

        return this.hooks.renderBlock(
            NODE_TO_BLOCK_TYPE[node.type.name],
            node.attrs.payload || {},
            this.slotAt(pos)
        ).then((answer) => {
            const current = this.view.state.doc.nodeAt(pos);
            if (!current || !NODE_TO_BLOCK_TYPE[current.type.name]) {
                return;
            }
            this.view.dispatch(this.view.state.tr.setNodeMarkup(pos, null, Object.assign(
                {},
                current.attrs,
                { payload: answer.payload || current.attrs.payload, html: answer.html || '' }
            )));
        });
    }

    deleteSelected() {
        const selected = this.selected();
        if (selected === null) {
            return;
        }
        this.view.dispatch(this.view.state.tr.delete(
            selected.pos,
            selected.pos + selected.node.nodeSize
        ));
    }

    /** Toolbar marks, for the prose block the cursor is in. */
    toggle(markName) {
        const mark = schema.marks[markName];
        if (!mark) {
            return;
        }
        toggleMark(mark)(this.view.state, this.view.dispatch);
        this.view.focus();
    }

    setLink(href) {
        const mark = schema.marks.link;
        const { from, to, empty } = this.view.state.selection;
        if (empty) {
            return;
        }
        const tr = this.view.state.tr;
        if (href) {
            tr.addMark(from, to, mark.create({ href }));
        } else {
            tr.removeMark(from, to, mark);
        }
        this.view.dispatch(tr);
        this.view.focus();
    }

    setHeading(level) {
        const { $from } = this.view.state.selection;
        const depth = $from.depth;
        if (depth < 1) {
            return;
        }
        const pos = $from.before(depth);
        const type = level === 0 ? schema.nodes.paragraph : schema.nodes.heading;
        this.view.dispatch(this.view.state.tr.setNodeMarkup(
            pos,
            type,
            level === 0 ? null : { level }
        ));
        this.view.focus();
    }

    list(kind) {
        wrapInList(kind === 'ordered' ? schema.nodes.ordered_list : schema.nodes.bullet_list)(
            this.view.state,
            this.view.dispatch
        );
        this.view.focus();
    }
}
