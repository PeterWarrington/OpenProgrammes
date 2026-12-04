// =============================================================================
// Typing behaviour across block boundaries.
// =============================================================================
//
// These are the four things the per-block editor could not do, and they are
// commands over the ONE document rather than handlers on a control:
//
//   ENTER          splits a paragraph; on an empty trailing paragraph it
//                  leaves the prose block and starts the NEXT one
//   BACKSPACE      at the start of a block merges it into the block above,
//                  or selects the block above when that is a picture, table,
//                  list of links and so on
//   DELETE         the same, forwards
//   MOD-Z / SHIFT  one undo history for the whole page
//
// Every one of them is asserted in Node, against the document model, in
// tests/js/document-model.test.js. That is the part of "the typing works"
// that can honestly be checked without a browser, so it is checked rather
// than claimed.
//
// No DOM here either: a ProseMirror command is (state, dispatch) -> bool.

import {
    chainCommands,
    createParagraphNear,
    deleteSelection,
    joinBackward,
    joinForward,
    liftEmptyBlock,
    selectNodeBackward,
    selectNodeForward,
    splitBlock,
    toggleMark,
} from 'prosemirror-commands';
import { splitListItem, liftListItem, wrapInList } from 'prosemirror-schema-list';
import { redo, undo } from 'prosemirror-history';
import { NodeSelection, TextSelection } from 'prosemirror-state';
import { schema } from './schema.js';

/**
 * Where the `prose` node containing the selection head starts, or null.
 *
 * @returns {{pos: number, depth: number, node: object, index: number, parent: object}|null}
 */
export function proseAround($pos) {
    for (let depth = $pos.depth; depth > 0; depth--) {
        const node = $pos.node(depth);
        if (node.type.name === 'prose') {
            return {
                pos: $pos.before(depth),
                depth: depth,
                node: node,
                index: $pos.index(depth - 1),
                parent: $pos.node(depth - 1),
            };
        }
    }

    return null;
}

/**
 * Enter on an EMPTY paragraph at the end of a prose block: drop that empty
 * paragraph and put a fresh prose block after this one.
 *
 * This is the "Enter at the end of a paragraph creates the next block"
 * behaviour, read the way every editor that has it reads it - one Enter makes
 * a paragraph, a second on the empty paragraph makes a new block. Doing it on
 * the FIRST Enter instead would make it impossible to write two paragraphs in
 * one prose block, and a prose block is a run of paragraphs.
 */
export function startNextBlock(state, dispatch) {
    const { $head, empty } = state.selection;
    if (!empty) {
        return false;
    }

    const prose = proseAround($head);
    if (prose === null || $head.depth !== prose.depth + 1) {
        return false;
    }

    const paragraph = $head.parent;
    if (paragraph.type.name !== 'paragraph' || paragraph.content.size !== 0) {
        return false;
    }
    // Only when it is the LAST thing in the block, and not the only thing -
    // a prose block must keep at least one paragraph.
    if ($head.index(prose.depth) !== prose.node.childCount - 1 || prose.node.childCount < 2) {
        return false;
    }

    if (dispatch) {
        const tr = state.tr;
        const paragraphStart = $head.before();
        // Remove the empty paragraph, then insert a new prose block after the
        // one we are in. Positions are taken before either edit and mapped,
        // because deleting shifts everything after it.
        tr.delete(paragraphStart, paragraphStart + paragraph.nodeSize);
        const after = tr.mapping.map(prose.pos + prose.node.nodeSize);
        const fresh = schema.nodes.prose.create(
            { slot: prose.node.attrs.slot },
            [schema.nodes.paragraph.create(null, [])]
        );
        tr.insert(after, fresh);
        tr.setSelection(TextSelection.near(tr.doc.resolve(after + 2)));
        dispatch(tr.scrollIntoView());
    }

    return true;
}

/**
 * Backspace at the very start of a prose block whose previous sibling is
 * another prose block: MERGE THEM.
 *
 * ProseMirror's own joinBackward does the right thing for most shapes, but
 * `prose` is a block-level wrapper inside a `column`, and the generic command
 * will not reach across two wrappers. This is the specific case, named, so
 * the behaviour is a decision rather than a side effect.
 */
export function mergeProseBackward(state, dispatch) {
    const { $head, empty } = state.selection;
    if (!empty || $head.parentOffset !== 0) {
        return false;
    }

    const prose = proseAround($head);
    if (prose === null || $head.index(prose.depth) !== 0 || prose.index === 0) {
        return false;
    }

    const before = prose.parent.child(prose.index - 1);
    if (before.type.name !== 'prose') {
        return false;
    }

    if (dispatch) {
        const tr = state.tr;
        // join() at the boundary between the two prose nodes folds the
        // second's paragraphs onto the end of the first's.
        tr.join(prose.pos);
        tr.setSelection(TextSelection.near(tr.doc.resolve(prose.pos - 1)));
        dispatch(tr.scrollIntoView());
    }

    return true;
}

/**
 * Backspace at the start of a prose block whose previous sibling is a
 * picture, a table, a list of links: SELECT IT.
 *
 * Deleting it outright on one keystroke would destroy something the person
 * cannot see the extent of. Selecting it means the next Backspace deletes it,
 * which is the behaviour of every editor that has atoms.
 */
export function selectAtomBackward(state, dispatch) {
    const { $head, empty } = state.selection;
    if (!empty || $head.parentOffset !== 0) {
        return false;
    }

    const prose = proseAround($head);
    if (prose === null || $head.index(prose.depth) !== 0 || prose.index === 0) {
        return false;
    }

    const before = prose.parent.child(prose.index - 1);
    if (before.type.name === 'prose' || !before.type.spec.atom) {
        return false;
    }

    if (dispatch) {
        const tr = state.tr;
        tr.setSelection(NodeSelection.create(tr.doc, prose.pos - before.nodeSize));
        dispatch(tr.scrollIntoView());
    }

    return true;
}

/**
 * Deleting a selected atom block, and leaving something to type into.
 *
 * A column that becomes empty gets a fresh prose block, because `column` is
 * `block*` and an empty one would have no cursor position at all - the
 * person would have deleted the picture and lost the ability to put anything
 * where it was.
 */
export function deleteSelectedBlock(state, dispatch) {
    const selection = state.selection;
    if (!(selection instanceof NodeSelection) || !selection.node.type.spec.atom) {
        return false;
    }

    if (dispatch) {
        const $from = selection.$from;
        const parent = $from.parent;
        const tr = state.tr;
        tr.delete(selection.from, selection.to);

        if (parent.childCount === 1 && (parent.type.name === 'column' || parent.type.name === 'doc')) {
            const at = tr.mapping.map(selection.from);
            tr.insert(at, schema.nodes.prose.create(
                { slot: parent.type.name === 'column' ? parent.attrs.slot : 'primary' },
                [schema.nodes.paragraph.create(null, [])]
            ));
            tr.setSelection(TextSelection.near(tr.doc.resolve(at + 2)));
        }

        dispatch(tr.scrollIntoView());
    }

    return true;
}

export const enterCommand = chainCommands(
    splitListItem(schema.nodes.list_item),
    startNextBlock,
    liftEmptyBlock,
    splitBlock
);

export const backspaceCommand = chainCommands(
    deleteSelectedBlock,
    deleteSelection,
    mergeProseBackward,
    selectAtomBackward,
    joinBackward,
    selectNodeBackward
);

export const deleteCommand = chainCommands(
    deleteSelectedBlock,
    deleteSelection,
    joinForward,
    selectNodeForward
);

/** The bindings, as prosemirror-keymap wants them. */
export function editorKeymap() {
    return {
        'Enter': enterCommand,
        'Backspace': backspaceCommand,
        'Mod-Backspace': backspaceCommand,
        'Delete': deleteCommand,
        'Mod-Delete': deleteCommand,
        'Mod-z': undo,
        'Shift-Mod-z': redo,
        'Mod-y': redo,
        'Mod-b': toggleMark(schema.marks.strong),
        'Mod-i': toggleMark(schema.marks.em),
        'Shift-Mod-8': wrapInList(schema.nodes.bullet_list),
        'Shift-Mod-9': wrapInList(schema.nodes.ordered_list),
        'Shift-Tab': liftListItem(schema.nodes.list_item),
        'Shift-Enter': (state, dispatch) => {
            if (dispatch) {
                dispatch(state.tr
                    .replaceSelectionWith(schema.nodes.hard_break.create())
                    .scrollIntoView());
            }
            return true;
        },
        'Mod-Enter': (state, dispatch) => createParagraphNear(state, dispatch),
    };
}
