// =============================================================================
// The document model, tested in Node, with no browser and no DOM.
// =============================================================================
//
// Two things are checked here, and they are the two things this wave was asked
// to prove about the editor rather than assert:
//
//   THE ROUND TRIP   editor document -> row groups + typed blocks -> and back,
//                    lossless, for a document containing several block types
//                    INCLUDING A TWO-COLUMN ROW. That last case is the one a
//                    per-block editor cannot represent at all.
//
//   THE TYPING       that the SCHEMA permits the Enter-splits and
//                    Backspace-merges the old editor could not do - run as
//                    real ProseMirror commands over a real EditorState, which
//                    is the part of "the keyboard works" that is honestly
//                    checkable without a browser. What is NOT checked here is
//                    what a browser does with the resulting DOM; that needs a
//                    browser and this wave did not have one.
//
// Run:  node tests/js/document-model.test.js
//
// Written against node's assert and a six-line runner rather than a test
// framework, because adding one to run two files is a dependency and a
// configuration file for something `node` already does.

import assert from 'assert';
import { EditorState, NodeSelection, TextSelection } from 'prosemirror-state';
import { schema } from '../../assets/js-admin/editor/schema.js';
import {
    carriesFields,
    documentFromApi,
    documentToApi,
    resetKeys,
    splitCarriedFields,
} from '../../assets/js-admin/editor/serialise.js';
import { htmlToProseContent, proseContentToHtml } from '../../assets/js-admin/editor/prosehtml.js';
import { enterCommand, backspaceCommand, editorKeymap } from '../../assets/js-admin/editor/keys.js';
import {
    blockInsertTarget,
    rowInsertPosition,
    slotAtPos,
} from '../../assets/js-admin/editor/editor.js';
import { emptyRow, emptyProse } from '../../assets/js-admin/editor/serialise.js';
import { history, undo } from 'prosemirror-history';

let passed = 0;
const failures = [];

function test(name, fn) {
    try {
        resetKeys();
        fn();
        passed += 1;
    } catch (error) {
        failures.push({ name, error });
    }
}

// =============================================================================
// Fixtures
// =============================================================================

/**
 * An ARTICLE with two rows. The first row is TWO COLUMNS - prose and a table
 * in the main column, links in the side column - which is the shape the whole
 * correction is about. The second row is one column with a picture in it.
 */
function articlePayload() {
    return {
        document: { id: 1, type: 'article', title: 'A Walk Along the Towpath' },
        rows: [
            { id: 11, key: 'r11', position: 0 },
            { id: 12, key: 'r12', position: 1 },
        ],
        blocks: [
            {
                id: 101, key: 'b101', rowKey: 'r11', slot: 'primary', position: 0,
                type: 'prose', editable: true, html: '<div class="component"></div>',
                payload: {
                    title: 'Setting off',
                    prose: '<p>Four miles of canal, three locks and one <strong>kingfisher</strong>.</p>'
                        + '<h3>The first lock</h3>'
                        + '<ul><li>A rope</li><li>A <a href="/programmes/b006q2x0">windlass</a></li></ul>',
                    image: 'p9000029',
                    imageCaption: 'The towpath at dawn',
                    quote: 'Four miles an hour is quite fast enough.',
                    quoteAttribution: 'The lock keeper',
                    clip: '',
                    mediaPosition: 'right',
                },
            },
            {
                id: 102, key: 'b102', rowKey: 'r11', slot: 'primary', position: 1,
                type: 'table', editable: true, html: '<div class="component"></div>',
                payload: {
                    title: 'Locks',
                    headings: ['Lock', 'Rise'],
                    rows: [['Hillmorton', '2.1m'], ['Braunston', '2.4m']],
                },
            },
            {
                id: 103, key: 'b103', rowKey: 'r11', slot: 'secondary', position: 2,
                type: 'links', editable: true, html: '<div class="component"></div>',
                payload: {
                    title: 'Elsewhere',
                    links: [{ title: 'The canal trust', url: 'https://example.org/canals' }],
                },
            },
            {
                id: 104, key: 'b104', rowKey: 'r12', slot: 'primary', position: 3,
                type: 'image', editable: true, html: '<div class="component"></div>',
                payload: { title: '', image: 'p9000030', caption: 'Braunston tunnel' },
            },
        ],
    };
}

/** A PROFILE: flat blocks, one of them in the onward-journey slot. */
function profilePayload() {
    return {
        document: { id: 3, type: 'profile', title: 'The Steerer' },
        rows: [],
        blocks: [
            {
                id: 201, key: 'b201', rowKey: null, slot: 'primary', position: 0,
                type: 'prose', editable: true, html: '',
                payload: {
                    title: '', prose: '<p>Thirty years on the cut.</p>', image: '',
                    imageCaption: '', quote: '', quoteAttribution: '', clip: '',
                    mediaPosition: 'right',
                },
            },
            {
                id: 202, key: 'b202', rowKey: null, slot: 'onward', position: 1,
                type: 'links', editable: true, html: '',
                payload: { title: 'More', links: [{ title: 'The crew', url: '/programmes' }] },
            },
        ],
    };
}

// =============================================================================
// The round trip
// =============================================================================

test('an article survives document -> rows + blocks unchanged, two-column row included', () => {
    const payload = articlePayload();
    const doc = documentFromApi(payload);
    const out = documentToApi(doc);

    assert.deepStrictEqual(
        out.rows,
        [{ id: 11, key: 'r11' }, { id: 12, key: 'r12' }],
        'the rows, in order, with their ids kept'
    );

    assert.strictEqual(out.blocks.length, 4, 'four blocks out for four blocks in');

    // The ORDER is the two-column property: the first row's primary column,
    // then its secondary column, then the second row. Positions are
    // renumbered from the order of the tree, which is what the server does.
    assert.deepStrictEqual(
        out.blocks.map((b) => [b.id, b.type, b.rowKey, b.slot, b.position]),
        [
            [101, 'prose', 'r11', 'primary', 0],
            [102, 'table', 'r11', 'primary', 1],
            [103, 'links', 'r11', 'secondary', 2],
            [104, 'image', 'r12', 'primary', 3],
        ]
    );

    // Every payload field of every block, byte for byte.
    const original = articlePayload().blocks;
    for (let i = 0; i < original.length; i++) {
        assert.deepStrictEqual(
            out.blocks[i].payload,
            original[i].payload,
            'payload of block ' + original[i].id + ' is unchanged'
        );
    }
});

test('a profile survives the round trip, including the onward-journey slot', () => {
    const out = documentToApi(documentFromApi(profilePayload()));

    assert.deepStrictEqual(out.rows, [], 'a profile has no rows');
    assert.deepStrictEqual(
        out.blocks.map((b) => [b.id, b.type, b.rowKey, b.slot, b.position]),
        [[201, 'prose', null, 'primary', 0], [202, 'links', null, 'onward', 1]]
    );
    assert.deepStrictEqual(out.blocks[0].payload, profilePayload().blocks[0].payload);
    assert.deepStrictEqual(out.blocks[1].payload, profilePayload().blocks[1].payload);
});

test('the round trip is idempotent: a second pass changes nothing', () => {
    const once = documentToApi(documentFromApi(articlePayload()));
    const again = documentToApi(documentFromApi(
        Object.assign(articlePayload(), { blocks: once.blocks.map((b, i) => Object.assign(
            {}, articlePayload().blocks[i], { payload: b.payload }
        )) })
    ));

    assert.deepStrictEqual(again.blocks.map((b) => b.payload), once.blocks.map((b) => b.payload));
});

test('prose HTML survives the trip through the document model', () => {
    const cases = [
        '<p>Plain words.</p>',
        '<p>With <strong>bold</strong> and <em>italic</em>.</p>',
        '<p>A <a href="/programmes/b006q2x0">link</a> in a sentence.</p>',
        '<h2>A heading</h2><p>And a paragraph.</p>',
        '<h3>Three</h3><h4>Four</h4><h5>Five</h5><h6>Six</h6>',
        '<ul><li>One</li><li>Two</li></ul>',
        '<ol><li>First</li><li>Second</li></ol>',
        '<p>Two</p><p>paragraphs</p>',
        '<p>A line<br>and another</p>',
        '<p>Nested <strong>bold with <em>italic</em></strong> inside.</p>',
        '<p>An <a href="https://example.org/x?a=1&amp;b=2">encoded</a> href.</p>',
        '<p>Angle &lt;brackets&gt; and an &amp; ampersand.</p>',
    ];

    for (const html of cases) {
        const node = schema.nodes.prose.create({}, htmlToProseContent(html, schema));
        assert.strictEqual(proseContentToHtml(node), html, 'round trip of ' + html);
    }
});

test('prose HTML outside the allow-list is unwrapped, keeping its words', () => {
    const node = schema.nodes.prose.create(
        {},
        htmlToProseContent('<div><b>x</b></div><span>y</span>', schema)
    );

    // `b` becomes `strong`, the div and the span are unwrapped and the loose
    // text is given a paragraph - the same three rules HtmlSanitiser applies.
    assert.strictEqual(proseContentToHtml(node), '<p><strong>x</strong>y</p>');
});

test('a block type the editor cannot place is left out rather than mangled', () => {
    const payload = articlePayload();
    payload.blocks.push({
        id: 999, key: 'b999', rowKey: 'r11', slot: 'primary', position: 9,
        type: 'quiz', editable: false, payload: { id: 'nope' },
    });

    const out = documentToApi(documentFromApi(payload));

    assert.strictEqual(out.blocks.length, 4, 'the quiz block is not in the document');
    assert.ok(!out.blocks.some((b) => b.type === 'quiz'));
});

// =============================================================================
// Typing
// =============================================================================

function stateFor(payload) {
    return EditorState.create({ doc: documentFromApi(payload), schema });
}

/** The position just inside the first paragraph of the first prose block. */
function firstProsePos(doc) {
    let found = null;
    doc.descendants((node, pos) => {
        if (found === null && node.type.name === 'paragraph') {
            found = pos + 1;
        }
    });

    return found;
}

function proseNodes(doc) {
    const out = [];
    doc.descendants((node, pos) => {
        if (node.type.name === 'prose') {
            out.push({ node, pos });
        }
    });

    return out;
}


/** Two prose blocks in the main column of one row - the merge/split case. */
function twoProseDoc(firstHtml, secondHtml) {
    return schema.nodes.doc.create(null, [
        schema.nodes.row_group.create({ key: 'r1' }, [
            schema.nodes.column.create({ slot: 'primary' }, [
                schema.nodes.prose.create({ key: 'b1' }, htmlToProseContent(firstHtml, schema)),
                schema.nodes.prose.create({ key: 'b2' }, htmlToProseContent(secondHtml, schema)),
            ]),
            schema.nodes.column.create({ slot: 'secondary' }, []),
        ]),
    ]);
}

test('Enter splits a paragraph inside a prose block', () => {
    let state = stateFor(articlePayload());
    const at = firstProsePos(state.doc);
    // In the middle of "Four miles..." - after the fourth character.
    state = state.apply(state.tr.setSelection(TextSelection.create(state.doc, at + 4)));

    const before = proseNodes(state.doc)[0].node.childCount;
    const ok = enterCommand(state, (tr) => { state = state.apply(tr); });

    assert.ok(ok, 'Enter is handled');
    assert.strictEqual(
        proseNodes(state.doc)[0].node.childCount,
        before + 1,
        'the prose block has one more paragraph'
    );
    assert.strictEqual(proseNodes(state.doc).length, 1, 'and no new prose block');
});

test('Enter on an empty trailing paragraph starts the NEXT block', () => {
    // A prose block whose last child is a paragraph, which is where a person
    // typing actually is when they press Enter twice.
    let state = EditorState.create({
        doc: twoProseDoc('<p>One</p><p>Two</p>', '<p>Already a second block</p>'),
        schema,
    });

    const prose = proseNodes(state.doc)[0];
    // The end of the LAST paragraph of the first prose block.
    const lastParagraph = prose.pos + prose.node.nodeSize - 1 - prose.node.lastChild.nodeSize;
    state = state.apply(state.tr.setSelection(TextSelection.create(
        state.doc,
        lastParagraph + 1 + prose.node.lastChild.content.size
    )));

    assert.ok(enterCommand(state, (tr) => { state = state.apply(tr); }), 'first Enter');
    assert.strictEqual(proseNodes(state.doc).length, 2, 'still two prose blocks');
    assert.strictEqual(
        proseNodes(state.doc)[0].node.childCount,
        3,
        'and a third, empty paragraph in the first one'
    );

    assert.ok(enterCommand(state, (tr) => { state = state.apply(tr); }), 'second Enter');
    assert.strictEqual(proseNodes(state.doc).length, 3, 'now there are three prose blocks');
    assert.strictEqual(
        proseNodes(state.doc)[0].node.childCount,
        2,
        'the empty paragraph was taken back out of the first block'
    );

    // The new block is a sibling of the one it came from, so it went where
    // the person was typing rather than to the end of the page.
    const all = proseNodes(state.doc);
    assert.strictEqual(
        state.doc.resolve(all[0].pos).parent.type.name,
        'column'
    );
    assert.strictEqual(
        state.doc.resolve(all[1].pos).parent,
        state.doc.resolve(all[0].pos).parent,
        'the new block is in the same column'
    );
});

test('Backspace at the start of a prose block merges it into the one above', () => {
    // Build the case directly: two prose blocks, one after the other.
    const doc = schema.nodes.doc.create(null, [
        schema.nodes.row_group.create({ key: 'r1' }, [
            schema.nodes.column.create({ slot: 'primary' }, [
                schema.nodes.prose.create({ key: 'b1' }, htmlToProseContent('<p>First</p>', schema)),
                schema.nodes.prose.create({ key: 'b2' }, htmlToProseContent('<p>Second</p>', schema)),
            ]),
            schema.nodes.column.create({ slot: 'secondary' }, []),
        ]),
    ]);

    let state = EditorState.create({ doc, schema });
    const second = proseNodes(state.doc)[1];
    state = state.apply(state.tr.setSelection(TextSelection.create(state.doc, second.pos + 2)));

    const ok = backspaceCommand(state, (tr) => { state = state.apply(tr); });

    assert.ok(ok, 'Backspace is handled');
    const after = proseNodes(state.doc);
    assert.strictEqual(after.length, 1, 'the two prose blocks are now one');
    assert.strictEqual(after[0].node.childCount, 2, 'with both paragraphs in it');
    assert.strictEqual(proseContentToHtml(after[0].node), '<p>First</p><p>Second</p>');
});

test('Backspace at the start of a prose block SELECTS a picture above it rather than deleting it', () => {
    const doc = schema.nodes.doc.create(null, [
        schema.nodes.row_group.create({ key: 'r1' }, [
            schema.nodes.column.create({ slot: 'primary' }, [
                schema.nodes.image_block.create({ key: 'b1', payload: { image: 'p9000029' } }),
                schema.nodes.prose.create({ key: 'b2' }, htmlToProseContent('<p>Words</p>', schema)),
            ]),
            schema.nodes.column.create({ slot: 'secondary' }, []),
        ]),
    ]);

    let state = EditorState.create({ doc, schema });
    const prose = proseNodes(state.doc)[0];
    state = state.apply(state.tr.setSelection(TextSelection.create(state.doc, prose.pos + 2)));

    assert.ok(backspaceCommand(state, (tr) => { state = state.apply(tr); }));
    assert.ok(state.selection instanceof NodeSelection, 'the picture is selected');
    assert.strictEqual(state.selection.node.type.name, 'image_block');

    // A second Backspace deletes it, and leaves the prose block behind.
    assert.ok(backspaceCommand(state, (tr) => { state = state.apply(tr); }));
    let images = 0;
    state.doc.descendants((node) => { if (node.type.name === 'image_block') { images++; } });
    assert.strictEqual(images, 0, 'now it is gone');
    assert.strictEqual(proseNodes(state.doc).length, 1, 'and the prose block is still there');
});

test('a column that would be emptied by deleting its only block keeps a place to type', () => {
    const doc = schema.nodes.doc.create(null, [
        schema.nodes.row_group.create({ key: 'r1' }, [
            schema.nodes.column.create({ slot: 'primary' }, [
                schema.nodes.image_block.create({ key: 'b1', payload: {} }),
            ]),
            schema.nodes.column.create({ slot: 'secondary' }, []),
        ]),
    ]);

    let state = EditorState.create({ doc, schema });
    state = state.apply(state.tr.setSelection(NodeSelection.create(state.doc, 2)));

    assert.ok(backspaceCommand(state, (tr) => { state = state.apply(tr); }));
    assert.strictEqual(proseNodes(state.doc).length, 1, 'an empty prose block took its place');
});

test('a selection can span two blocks, which is what a per-block editor could not do', () => {
    let state = EditorState.create({
        doc: twoProseDoc('<p>First block</p>', '<p>Second block</p>'),
        schema,
    });

    const [first, second] = proseNodes(state.doc);
    const boundary = first.pos + first.node.nodeSize;

    const selection = TextSelection.between(
        state.doc.resolve(first.pos + 4),
        state.doc.resolve(second.pos + 4)
    );
    state = state.apply(state.tr.setSelection(selection));

    assert.ok(!state.selection.empty, 'the selection is not empty');
    assert.ok(state.selection.from < boundary, 'it starts in the first block');
    assert.ok(state.selection.to > boundary, 'and ends in the second');

    // And it can be replaced in one step, across the boundary, which is the
    // thing a stack of separate editors cannot do at all.
    state = state.apply(state.tr.insertText('joined'));
    assert.strictEqual(proseNodes(state.doc).length, 1, 'the two blocks became one');
    assert.strictEqual(
        proseContentToHtml(proseNodes(state.doc)[0].node),
        '<p>Fijoinedcond block</p>'
    );
});

test('a pull quote is a block of its own and survives the round trip', () => {
    const payload = {
        document: { id: 1, type: 'article', title: 'A Walk Along the Towpath' },
        rows: [{ id: 11, key: 'r11', position: 0 }],
        blocks: [
            {
                id: 101, key: 'b101', rowKey: 'r11', slot: 'primary', position: 0,
                type: 'prose', editable: true, html: '',
                payload: {
                    title: '', prose: '<p>Words.</p>', image: '', imageCaption: '',
                    quote: '', quoteAttribution: '', clip: '', mediaPosition: 'right',
                },
            },
            {
                id: 102, key: 'b102', rowKey: 'r11', slot: 'primary', position: 1,
                type: 'pullQuote', editable: true, html: '',
                payload: {
                    quote: 'Four miles an hour is quite fast enough.',
                    quoteAttribution: 'The lock keeper',
                },
            },
        ],
    };

    const out = documentToApi(documentFromApi(payload));

    assert.deepStrictEqual(
        out.blocks.map((b) => [b.id, b.type, b.position]),
        [[101, 'prose', 0], [102, 'pullQuote', 1]]
    );
    assert.deepStrictEqual(out.blocks[1].payload, payload.blocks[1].payload);
});

test('splitting a Text block\'s carried picture and quote is deterministic', () => {
    const doc = documentFromApi(articlePayload());
    let prose = null;
    doc.descendants((node, pos) => {
        if (prose === null && node.type.name === 'prose') {
            prose = node;
        }
    });

    assert.ok(carriesFields(prose), 'the fixture\'s Text block does carry a picture and a quote');

    const { prose: attrs, extra } = splitCarriedFields(prose);

    // The order is fixed: picture first, then quote. Twice over the same
    // input gives the same answer, which is what makes it safe to offer as a
    // button rather than something that happens on loading.
    assert.deepStrictEqual(
        extra.map((node) => node.type.name),
        ['image_block', 'pull_quote_block']
    );
    assert.deepStrictEqual(extra[0].attrs.payload, {
        title: '',
        image: 'p9000029',
        caption: 'The towpath at dawn',
    });
    assert.deepStrictEqual(extra[1].attrs.payload, {
        quote: 'Four miles an hour is quite fast enough.',
        quoteAttribution: 'The lock keeper',
    });

    // And the Text block keeps its words and its heading, and nothing else.
    assert.strictEqual(attrs.payload.title, 'Setting off');
    assert.strictEqual(attrs.payload.image, '');
    assert.strictEqual(attrs.payload.quote, '');
    assert.strictEqual(attrs.payload.imageCaption, '');
    assert.strictEqual(attrs.payload.quoteAttribution, '');
    assert.ok(attrs.payload.prose.indexOf('kingfisher') !== -1);

    const second = splitCarriedFields(prose);
    assert.deepStrictEqual(
        second.extra.map((node) => node.attrs.payload),
        extra.map((node) => node.attrs.payload)
    );
});

test('a Text block with neither a picture nor a quote is not offered the split', () => {
    const doc = documentFromApi(profilePayload());
    let prose = null;
    doc.descendants((node) => {
        if (prose === null && node.type.name === 'prose') {
            prose = node;
        }
    });

    assert.ok(prose !== null);
    assert.strictEqual(carriesFields(prose), false);
});

test('every picture and pull quote in a document is SELECTABLE as a unit', () => {
    // This is the mechanical half of "you can click it". A standalone picture
    // or pull quote is an atom node, and an atom node admits a NodeSelection
    // at its own position - which is what the node view's click handler
    // creates and what the inspector reads. What this does NOT prove is that
    // a mouse event in a browser reaches that handler; that needs a browser.
    //
    // It matters because the fault it guards against is the one the user hit:
    // media carried INSIDE a Text block has no position of its own, so no
    // NodeSelection can name it, so nothing can select it. Media in its own
    // block always can.
    const payload = {
        document: { id: 1, type: 'article', title: 'A Walk Along the Towpath' },
        rows: [{ id: 11, key: 'r11', position: 0 }],
        blocks: [
            {
                id: 1, key: 'b1', rowKey: 'r11', slot: 'primary', position: 0,
                type: 'prose', editable: true, html: '',
                payload: {
                    title: '', prose: '<p>Words.</p>', image: '', imageCaption: '',
                    quote: '', quoteAttribution: '', clip: '', mediaPosition: 'right',
                },
            },
            {
                id: 14, key: 'b14', rowKey: 'r11', slot: 'primary', position: 1,
                type: 'image', editable: true, html: '',
                payload: {
                    title: '', image: 'p9000029',
                    caption: 'A kingfisher, seen from the water',
                },
            },
            {
                id: 15, key: 'b15', rowKey: 'r11', slot: 'primary', position: 2,
                type: 'pullQuote', editable: true, html: '',
                payload: {
                    quote: 'Four miles took most of an afternoon, which was the point.',
                    quoteAttribution: 'The crew',
                },
            },
            {
                id: 5, key: 'b5', rowKey: 'r11', slot: 'secondary', position: 3,
                type: 'links', editable: true, html: '',
                payload: { title: 'Elsewhere', links: [] },
            },
        ],
    };

    const state = EditorState.create({ doc: documentFromApi(payload), schema });

    const atoms = [];
    state.doc.descendants((node, pos) => {
        if (node.type.spec.atom) {
            atoms.push({ node, pos });
        }
    });

    assert.deepStrictEqual(
        atoms.map((each) => each.node.type.name),
        ['image_block', 'pull_quote_block', 'links_block'],
        'the picture, the pull quote and the links are atoms'
    );

    for (const { node, pos } of atoms) {
        assert.ok(
            NodeSelection.isSelectable(node),
            node.type.name + ' is selectable'
        );

        const selection = NodeSelection.create(state.doc, pos);
        assert.strictEqual(
            selection.node.type.name,
            node.type.name,
            'a NodeSelection at its position names it'
        );
        assert.strictEqual(selection.from, pos);
        assert.strictEqual(selection.to, pos + node.nodeSize);

        // And the editor's own "what is selected" answer agrees, which is
        // what decides whose settings the inspector shows.
        const selected = state.apply(state.tr.setSelection(selection)).selection;
        assert.ok(selected instanceof NodeSelection);
        assert.strictEqual(selected.node.attrs.payload, node.attrs.payload);
    }
});

test('a Text block carrying media gives that media NO position of its own', () => {
    // The gap, stated as a test so it is a known property rather than a
    // surprise. `prose` carries the picture and the quote in its ATTRS, so
    // there is nothing in the document tree to point a selection at - which
    // is exactly why the fix was to convert them into blocks and not to try
    // to make the carried state clickable.
    const doc = documentFromApi(articlePayload());
    const state = EditorState.create({ doc, schema });

    let prose = null;
    state.doc.descendants((node, pos) => {
        if (prose === null && node.type.name === 'prose') {
            prose = { node, pos };
        }
    });

    assert.ok(carriesFields(prose.node), 'this fixture still carries media');

    let atoms = 0;
    prose.node.descendants((node) => {
        if (node.type.spec.atom) {
            atoms++;
        }
    });
    assert.strictEqual(atoms, 0, 'and none of it is a node, so none of it is selectable');

    // After the conversion it is, which is the whole point.
    const { extra } = splitCarriedFields(prose.node);
    for (const node of extra) {
        assert.ok(NodeSelection.isSelectable(node), node.type.name + ' is selectable once split');
    }
});

test('there is ONE undo history over the whole page', () => {
    // The history plugin is what makes this true; the assertion is that one
    // undo, applied once, takes back an edit made anywhere in the document -
    // which is the property the per-block editor did not have, because each
    // block had a history of its own.
    let state = EditorState.create({
        doc: documentFromApi(articlePayload()),
        schema,
        plugins: [history()],
    });

    const at = firstProsePos(state.doc);
    state = state.apply(state.tr.insertText('XX', at));
    assert.ok(
        proseContentToHtml(proseNodes(state.doc)[0].node).indexOf('XX') !== -1,
        'the edit landed'
    );

    assert.ok(undo(state, (tr) => { state = state.apply(tr); }), 'undo ran');
    assert.strictEqual(
        proseContentToHtml(proseNodes(state.doc)[0].node).indexOf('XX'),
        -1,
        'and took the edit back out'
    );
});

// =============================================================================
// THE EMPTY DOCUMENT
// =============================================================================
//
// `doc` is `(row_group | block)*` - a `*`, not a `+` - so a page with nothing
// on it is a LEGAL document, and since the seed ships no pages at all it is
// also the state every page anybody makes starts in. It is not an edge case;
// it is the only way in.
//
// The fault these were written for: the article template only rendered the
// `data-edit-region="body"` element when the article had rows, so a blank
// article mounted no editor and neither "Add a row" nor "Add a block" could
// do anything. That half of it is a template fault and is checked by
// `local/bin/wysiwyg-blank-page.sh`. This half is the model's: given an empty
// document, the insert has to decide position 0 rather than nothing.

/** An ARTICLE with no rows and no blocks: what "New page" creates. */
function blankArticlePayload() {
    return { document: { id: 9, type: 'article', title: 'A Blank Article' }, rows: [], blocks: [] };
}

/** A PROFILE with no blocks. No rows either - a profile never has any. */
function blankProfilePayload() {
    return { document: { id: 10, type: 'profile', title: 'A Blank Profile' }, rows: [], blocks: [] };
}

test('an empty document is a legal document and survives the round trip as empty', () => {
    const doc = documentFromApi(blankArticlePayload());
    assert.strictEqual(doc.childCount, 0, 'nothing in it');
    assert.strictEqual(doc.content.size, 0, 'and so position 0 is the end of it');
    doc.check();

    const out = documentToApi(doc);
    assert.deepStrictEqual(out.rows, [], 'no rows invented');
    assert.deepStrictEqual(out.blocks, [], 'and no block nobody asked for');
});

test('a row goes into an empty document at position 0', () => {
    const state = EditorState.create({ doc: documentFromApi(blankArticlePayload()), schema });

    const at = rowInsertPosition(state.doc);
    assert.strictEqual(at, 0, 'position 0, because there is nothing to insert after');

    // And the insert is one ProseMirror can actually make: a transform that
    // the schema refuses throws here rather than silently doing nothing,
    // which is how "the button does nothing" would show up.
    const tr = state.tr.insert(at, emptyRow());
    assert.ok(tr.docChanged, 'the document changed');
    tr.doc.check();
    assert.strictEqual(tr.doc.childCount, 1, 'one row');
    assert.strictEqual(tr.doc.child(0).type.name, 'row_group');
    assert.strictEqual(tr.doc.child(0).childCount, 2, 'with its two columns');

    // The selection the command puts in the new row has to resolve, or the
    // dispatch throws and the row is never committed.
    const selection = TextSelection.near(tr.doc.resolve(at + 3));
    assert.ok(selection, 'and the cursor lands inside it');

    // One row, one empty prose block: the save sends exactly that.
    const out = documentToApi(tr.doc);
    assert.strictEqual(out.rows.length, 1, 'the save carries the row');
    assert.strictEqual(out.blocks.length, 1, 'and the empty text block in it');
    assert.strictEqual(out.blocks[0].slot, 'primary');
});

test('a block goes into an empty ARTICLE by making a row first', () => {
    const state = EditorState.create({ doc: documentFromApi(blankArticlePayload()), schema });

    const target = blockInsertTarget(state.doc, null, true);
    assert.strictEqual(target.at, 0, 'at position 0');
    assert.strictEqual(target.needsRow, true, 'but a row has to exist first');
    assert.strictEqual(target.slot, 'primary');

    // What insertBlock() then does: make the row, ask again.
    const withRow = state.apply(state.tr.insert(target.at, emptyRow()));
    const second = blockInsertTarget(withRow.doc, null, true);
    assert.strictEqual(second.needsRow, false, 'now there is a column to put it in');
    assert.strictEqual(second.slot, 'primary');

    const block = schema.nodes.table_block.create({ key: 'b1', slot: 'primary', payload: {}, html: '' });
    const tr = withRow.tr.insert(second.at, block);
    tr.doc.check();
    const out = documentToApi(tr.doc);
    assert.strictEqual(out.rows.length, 1, 'one row');
    assert.strictEqual(out.blocks.length, 2, 'the empty text block and the new one');
    assert.strictEqual(out.blocks[1].type, 'table', 'and the new one is what was asked for');
});

test('a block goes into an empty PROFILE at position 0, with no row', () => {
    const state = EditorState.create({ doc: documentFromApi(blankProfilePayload()), schema });

    const target = blockInsertTarget(state.doc, null, false);
    assert.strictEqual(target.at, 0, 'position 0');
    assert.strictEqual(target.needsRow, false, 'a profile has no rows to need');
    assert.strictEqual(target.slot, 'primary');

    const tr = state.tr.insert(target.at, emptyProse('primary'));
    tr.doc.check();
    assert.strictEqual(tr.doc.childCount, 1, 'the block sits directly in the document');
    assert.strictEqual(tr.doc.child(0).type.name, 'prose');

    const out = documentToApi(tr.doc);
    assert.strictEqual(out.rows.length, 0, 'and no row group was invented for it');
    assert.strictEqual(out.blocks.length, 1);
    assert.strictEqual(out.blocks[0].slot, 'primary', 'it carries its slot instead');
});

test('an article EMPTIED by deleting its last row is the same case again', () => {
    // The state most likely to be missed: arrived at from the other
    // direction, by taking everything out, which is what Delete on the last
    // block does.
    let state = EditorState.create({ doc: documentFromApi(articlePayload()), schema });
    state = state.apply(state.tr.delete(0, state.doc.content.size));

    assert.strictEqual(state.doc.childCount, 0, 'emptied');
    assert.strictEqual(rowInsertPosition(state.doc), 0, 'and a row still goes in at 0');

    const target = blockInsertTarget(state.doc, null, true);
    assert.strictEqual(target.at, 0);
    assert.strictEqual(target.needsRow, true);

    const tr = state.tr.insert(0, emptyRow());
    tr.doc.check();
    assert.strictEqual(tr.doc.childCount, 1, 'and the row lands');
});

test('with something selected a block still goes after it, in its own column', () => {
    // The regression guard for the refactor that made the empty case
    // testable: the ordinary case has to answer exactly as it did.
    const state = EditorState.create({ doc: documentFromApi(articlePayload()), schema });

    let secondary = null;
    state.doc.descendants((node, pos) => {
        if (secondary === null && node.attrs && node.attrs.slot === 'secondary'
            && node.type.name !== 'column') {
            secondary = { node, pos };
        }
    });
    assert.ok(secondary, 'the fixture has a block in its side column');

    const target = blockInsertTarget(state.doc, secondary, true);
    assert.strictEqual(target.at, secondary.pos + secondary.node.nodeSize, 'immediately after it');
    assert.strictEqual(target.needsRow, false);
    assert.strictEqual(target.slot, 'secondary', 'and in the column it is in');
    assert.strictEqual(slotAtPos(state.doc, secondary.pos), 'secondary');
});

test('every key the editor binds resolves to a command', () => {
    const map = editorKeymap();
    for (const [key, command] of Object.entries(map)) {
        assert.strictEqual(typeof command, 'function', key + ' is bound to a command');
    }
    for (const key of ['Enter', 'Backspace', 'Delete', 'Mod-z', 'Shift-Mod-z']) {
        assert.ok(map[key], key + ' is bound');
    }
});

// -----------------------------------------------------------------------------

if (failures.length) {
    console.log('');
    for (const { name, error } of failures) {
        console.log('FAIL  ' + name);
        console.log('      ' + (error && error.message ? error.message : error));
        if (error && error.stack) {
            console.log('      ' + error.stack.split('\n').slice(1, 4).join('\n      '));
        }
    }
    console.log('');
    console.log(passed + ' passed, ' + failures.length + ' failed.');
    process.exit(1);
}

console.log(passed + ' passed, 0 failed.');
