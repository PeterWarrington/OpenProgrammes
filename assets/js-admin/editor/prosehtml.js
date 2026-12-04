// =============================================================================
// Prose HTML <-> prose_content nodes, hand-written, both ways, with no DOM.
// =============================================================================
//
// A prose block's body is stored as HTML, and after App\Admin\Editorial
// \HtmlSanitiser has been over it that HTML contains EXACTLY these tags
//
//     a br em h2 h3 h4 h5 h6 li ol p strong ul
//
// and exactly one attribute, `href` on `a`. There is no other case to handle,
// because the sanitiser runs on the way in AND on the way out (BlockFactory),
// so a row written by an import or a hand-run UPDATE has been through it too.
//
// ===================== WHY HAND-WRITTEN ==================================
//
// ProseMirror ships a DOMParser, and the editor uses it for what the BROWSER
// hands over - a paste from a word processor, a keystroke. But loading a
// stored payload and writing one back has to work in Node, with no DOM, so
// that the round trip can be TESTED - and the round trip is the contract this
// wave was asked to prove. Pulling in jsdom to test a twelve-tag grammar
// would be a dependency and a second idea of what HTML is; two hundred lines
// of recursive descent over a closed tag set is smaller than that and is the
// same choice, for the same reason, that HtmlSanitiser is hand-written.
//
// Anything outside the allow-list is unwrapped rather than dropped, keeping
// its words, for the reason the sanitiser gives: losing an editor's text to a
// paste is not acceptable. Serialising only ever emits the allow-list, so a
// save cannot produce something the sanitiser will change.

const INLINE_TAGS = { strong: 'strong', b: 'strong', em: 'em', i: 'em', a: 'link', br: 'br' };
const HEADINGS = { h2: 2, h3: 3, h4: 4, h5: 5, h6: 6 };

const TOKEN = /<\/?([a-zA-Z0-9]+)((?:"[^"]*"|'[^']*'|[^>])*?)\/?>/g;

/**
 * Split HTML into a flat list of tokens.
 *
 * Comments, doctypes and processing instructions are discarded; the sanitiser
 * removes them, so a payload containing one did not come from this
 * application and is not worth a grammar of its own.
 */
function tokenise(html) {
    const tokens = [];
    let last = 0;
    let match;

    const source = String(html == null ? '' : html).replace(/<!--[\s\S]*?-->/g, '');

    TOKEN.lastIndex = 0;
    while ((match = TOKEN.exec(source)) !== null) {
        if (match.index > last) {
            tokens.push({ kind: 'text', text: source.slice(last, match.index) });
        }
        const raw = match[0];
        tokens.push({
            kind: raw[1] === '/' ? 'close' : 'open',
            tag: match[1].toLowerCase(),
            attrs: match[2] || '',
            selfClosing: /\/>$/.test(raw),
        });
        last = match.index + raw.length;
    }
    if (last < source.length) {
        tokens.push({ kind: 'text', text: source.slice(last) });
    }

    return tokens;
}

const ENTITIES = {
    amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ',
    hellip: '…', mdash: '—', ndash: '–',
    lsquo: '‘', rsquo: '’', ldquo: '“', rdquo: '”',
};

function decode(text) {
    return String(text).replace(/&(#x?[0-9a-fA-F]+|[a-zA-Z]+);/g, (whole, body) => {
        if (body[0] === '#') {
            const code = body[1] === 'x' || body[1] === 'X'
                ? parseInt(body.slice(2), 16)
                : parseInt(body.slice(1), 10);
            return Number.isFinite(code) && code > 0 ? String.fromCodePoint(code) : whole;
        }
        const named = ENTITIES[body.toLowerCase()];
        return named === undefined ? whole : named;
    });
}

function encode(text) {
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function hrefOf(attrs) {
    const match = /href\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(attrs || '');
    if (!match) {
        return null;
    }
    const value = match[2] !== undefined ? match[2] : (match[3] !== undefined ? match[3] : match[4]);

    return decode(value || '');
}

// =============================================================================
// HTML -> nodes
// =============================================================================

/**
 * @param {string} html
 * @param {import('prosemirror-model').Schema} schema
 * @returns {import('prosemirror-model').Node[]} prose_content nodes
 */
export function htmlToProseContent(html, schema) {
    const tokens = tokenise(html);
    const out = [];

    // The parser is a small state machine over four containers: nothing, a
    // textblock (p or h), a list, and a list item. Every token either opens
    // one, closes one, or is inline content for whichever is innermost.
    let block = null;          // { type: 'paragraph'|'heading', level, inline: [] }
    let list = null;           // { type: 'bullet_list'|'ordered_list', items: [] }
    let item = null;           // { blocks: [] }
    let marks = [];

    const flushBlock = () => {
        if (block === null) {
            return;
        }
        const node = block.type === 'heading'
            ? schema.nodes.heading.create({ level: block.level }, block.inline)
            : schema.nodes.paragraph.create(null, block.inline);
        block = null;

        if (item !== null) {
            item.blocks.push(node);
        } else if (list !== null) {
            // A stray paragraph inside a list and outside an item: give it an
            // item of its own rather than lose it.
            list.items.push(schema.nodes.list_item.create(null, [node]));
        } else {
            out.push(node);
        }
    };

    const flushItem = () => {
        if (item === null) {
            return;
        }
        flushBlock();
        const blocks = item.blocks.length
            ? item.blocks
            : [schema.nodes.paragraph.create(null, [])];
        (list ? list.items : out).push(
            list ? schema.nodes.list_item.create(null, blocks) : blocks[0]
        );
        item = null;
    };

    const flushList = () => {
        if (list === null) {
            return;
        }
        flushItem();
        if (list.items.length) {
            out.push(schema.nodes[list.type].create(null, list.items));
        }
        list = null;
    };

    const addInline = (node) => {
        if (block === null) {
            block = { type: 'paragraph', level: 2, inline: [] };
        }
        block.inline.push(node);
    };

    for (const token of tokens) {
        if (token.kind === 'text') {
            const text = decode(token.text);
            // Whitespace between block tags is formatting, not content.
            if (block === null && /^\s*$/.test(text)) {
                continue;
            }
            if (text !== '') {
                addInline(schema.text(text, marks));
            }
            continue;
        }

        const tag = token.tag;

        if (token.kind === 'open') {
            if (tag === 'p' || HEADINGS[tag] !== undefined) {
                flushBlock();
                marks = [];
                block = HEADINGS[tag] !== undefined
                    ? { type: 'heading', level: HEADINGS[tag], inline: [] }
                    : { type: 'paragraph', level: 2, inline: [] };
                continue;
            }
            if (tag === 'ul' || tag === 'ol') {
                flushBlock();
                flushList();
                list = { type: tag === 'ul' ? 'bullet_list' : 'ordered_list', items: [] };
                continue;
            }
            if (tag === 'li') {
                flushItem();
                item = { blocks: [] };
                continue;
            }
            if (tag === 'br') {
                addInline(schema.nodes.hard_break.create());
                continue;
            }
            const inline = INLINE_TAGS[tag];
            if (inline === 'link') {
                const href = hrefOf(token.attrs);
                if (href !== null && href !== '') {
                    marks = marks.concat([schema.marks.link.create({ href })]);
                }
                continue;
            }
            if (inline === 'strong' || inline === 'em') {
                marks = marks.concat([schema.marks[inline].create()]);
                continue;
            }
            // Not in the allow-list: UNWRAP. Its words are kept, which is the
            // sanitiser's rule and is the one that matters to a person who
            // just pasted three paragraphs out of a word processor.
            continue;
        }

        // kind === 'close'
        if (tag === 'p' || HEADINGS[tag] !== undefined) {
            flushBlock();
            marks = [];
            continue;
        }
        if (tag === 'ul' || tag === 'ol') {
            flushList();
            continue;
        }
        if (tag === 'li') {
            flushItem();
            continue;
        }
        const inline = INLINE_TAGS[tag];
        if (inline === 'link') {
            marks = marks.filter((mark) => mark.type.name !== 'link');
            continue;
        }
        if (inline === 'strong' || inline === 'em') {
            marks = marks.filter((mark) => mark.type.name !== inline);
        }
    }

    flushBlock();
    flushList();

    // A prose node's content is `prose_content+`: it may not be empty, and a
    // block with no words is a block somebody is about to type into.
    if (out.length === 0) {
        out.push(schema.nodes.paragraph.create(null, []));
    }

    return out;
}

// =============================================================================
// nodes -> HTML
// =============================================================================

/**
 * The inverse. Emits only the sanitiser's allow-list, so what this produces
 * survives a save unchanged - which is what makes the round trip lossless.
 *
 * @param {import('prosemirror-model').Node} proseNode a `prose` node
 */
export function proseContentToHtml(proseNode) {
    const parts = [];
    proseNode.forEach((child) => parts.push(blockToHtml(child)));

    return parts.join('');
}

function blockToHtml(node) {
    switch (node.type.name) {
        case 'paragraph':
            return '<p>' + inlineToHtml(node) + '</p>';
        case 'heading':
            return '<h' + node.attrs.level + '>' + inlineToHtml(node) + '</h' + node.attrs.level + '>';
        case 'bullet_list':
        case 'ordered_list': {
            const tag = node.type.name === 'bullet_list' ? 'ul' : 'ol';
            const items = [];
            node.forEach((item) => {
                const inner = [];
                item.forEach((child) => inner.push(blockToHtml(child)));
                // A one-paragraph item is written as bare inline content,
                // because that is what the sanitiser's allow-list produces
                // from `<li>text</li>` and a round trip has to be stable.
                items.push(
                    '<li>' + (item.childCount === 1 && item.firstChild.type.name === 'paragraph'
                        ? inlineToHtml(item.firstChild)
                        : inner.join('')) + '</li>'
                );
            });
            return '<' + tag + '>' + items.join('') + '</' + tag + '>';
        }
        default:
            return '';
    }
}

/**
 * Inline content, with the marks turned back into nesting.
 *
 * The order is fixed - link outside, then strong, then em - so that the same
 * document always serialises to the same bytes. Without that the round trip
 * would be lossless in meaning and not in text, and "byte-identical GET ->
 * save -> GET" would stop being a thing that can be asserted.
 */
const MARK_ORDER = ['link', 'strong', 'em'];

function inlineToHtml(node) {
    const out = [];
    let open = [];

    const closeDownTo = (depth) => {
        while (open.length > depth) {
            const mark = open.pop();
            out.push(mark === 'link' ? '</a>' : '</' + mark + '>');
        }
    };

    node.forEach((child) => {
        if (child.type.name === 'hard_break') {
            closeDownTo(0);
            open = [];
            out.push('<br>');
            return;
        }

        const marks = MARK_ORDER.filter((name) => child.marks.some((m) => m.type.name === name));

        let shared = 0;
        while (shared < open.length && shared < marks.length && open[shared] === marks[shared]) {
            shared++;
        }
        closeDownTo(shared);

        for (let i = shared; i < marks.length; i++) {
            const name = marks[i];
            if (name === 'link') {
                const link = child.marks.find((m) => m.type.name === 'link');
                out.push('<a href="' + encodeAttr(link.attrs.href) + '">');
            } else {
                out.push('<' + name + '>');
            }
            open.push(name);
        }

        out.push(encode(child.text || ''));
    });

    closeDownTo(0);

    return out.join('');
}

function encodeAttr(value) {
    return encode(value).replace(/"/g, '&quot;');
}

/** Exported for the tests, which assert the tokeniser's contract directly. */
export const internals = { tokenise, decode, encode };
