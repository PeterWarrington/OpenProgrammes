// =============================================================================
// TWO PIECES OF THE ADMIN'S BROWSER CODE THAT NEED NO BROWSER.
// =============================================================================
//
//   1. THE FORM SCREENS' PICKER DEGRADES - assets/js-admin/forms/takeover.js
//   2. WHERE A DRAGGED THING LANDS - `reordered()` in
//      assets/js-admin/editor/dragorder.js
//
// Both are deliberately written as functions over plain data with the DOM
// kept out of them, which is what makes them checkable here. The parts that
// are genuinely about a browser - that React mounts, that a drag actually
// starts, that the drop indicator appears in the right place - are NOT
// checked here and need a browser.
//
// =============================================================================
//
// What this proves is the promise made in the task that started it: a picker
// on a form screen "must degrade to the working plain select if the JS
// fails - these screens are the fallback path for everything the editing
// surface cannot do, so they must not become the fragile one."
//
// Which is a property of assets/js-admin/forms/takeover.js, and takeover.js
// touches no React and no `window`: it uses querySelector, createElement,
// insertBefore, removeChild, getAttribute and a few properties, and nothing
// else. So a hand-written stub of that much DOM - sixty lines - can drive it
// and check the contract exactly, with no jsdom, no browser and no new
// dependency. This is the same argument prosehtml.js is written on: over a
// closed, known-small surface, a stub is smaller than a DOM implementation
// and says more about what is actually relied on.
//
// WHAT IS NOT CHECKED HERE, said plainly: that React mounts, that the panel
// looks right, that a keystroke reaches the search box. Those need a browser.
// What is checked is everything the degradation promise consists of -
// WHICH ELEMENT SUBMITS, under which name, with which value, and that the
// page can be put back exactly as the server sent it.
//
// Run:  node tests/js/form-picker.test.js

import assert from 'assert';
import { reordered } from '../../assets/js-admin/editor/dragorder.js';
import { takeOver } from '../../assets/js-admin/forms/takeover.js';

let passed = 0;
const failures = [];

function test(name, fn) {
    try {
        fn();
        passed += 1;
    } catch (error) {
        failures.push({ name, error });
    }
}

// =============================================================================
// Sixty lines of DOM: enough for takeover.js and not one method more, so that
// what the stub implements IS the list of what takeover.js depends on.
// =============================================================================

class El {
    constructor(tag) {
        this.tagName = String(tag).toUpperCase();
        this.children = [];
        this.parentNode = null;
        this.attributes = {};
        this.textContent = '';
        this.hidden = false;
        this.focused = false;
    }

    get name() { return this.attributes.name || ''; }
    set name(value) { this.attributes.name = value; }

    get id() { return this.attributes.id || ''; }
    set id(value) { this.attributes.id = value; }

    get value() { return this.attributes.value || ''; }
    set value(value) { this.attributes.value = value; }

    get className() { return this.attributes.class || ''; }
    set className(value) { this.attributes.class = value; }

    get disabled() { return Boolean(this.attributes.disabled); }
    set disabled(value) { this.attributes.disabled = value; }

    get type() { return this.attributes.type || ''; }
    set type(value) { this.attributes.type = value; }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name)
            ? this.attributes[name]
            : null;
    }

    setAttribute(name, value) { this.attributes[name] = String(value); }
    hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name); }
    removeAttribute(name) { delete this.attributes[name]; }
    focus() { this.focused = true; }

    append(child) {
        child.parentNode = this;
        this.children.push(child);

        return child;
    }

    insertBefore(child, reference) {
        child.parentNode = this;
        const at = reference ? this.children.indexOf(reference) : -1;
        if (at < 0) {
            this.children.push(child);
        } else {
            this.children.splice(at, 0, child);
        }

        return child;
    }

    removeChild(child) {
        const at = this.children.indexOf(child);
        if (at >= 0) {
            this.children.splice(at, 1);
            child.parentNode = null;
        }

        return child;
    }

    get nextSibling() {
        if (!this.parentNode) {
            return null;
        }
        const at = this.parentNode.children.indexOf(this);

        return this.parentNode.children[at + 1] || null;
    }

    /** Only the two shapes takeover.js asks for: a tag, and option[value=""]. */
    querySelector(selector) {
        const option = /^option\[value="(.*)"\]$/.exec(selector);
        const byClass = /^\.([a-z0-9_-]+)$/i.exec(selector);

        return this.find((element) => {
            if (option) {
                return element.tagName === 'OPTION' && element.value === option[1];
            }
            if (byClass) {
                return element.className.split(/\s+/).indexOf(byClass[1]) >= 0;
            }

            return element.tagName === selector.toUpperCase();
        });
    }

    find(matches) {
        for (const child of this.children) {
            if (matches(child)) {
                return child;
            }
            const deeper = child.find(matches);
            if (deeper) {
                return deeper;
            }
        }

        return null;
    }

    /** Every element that submits a value, by name - which is the point. */
    submitted() {
        const found = [];
        const walk = (element) => {
            if (element.name) {
                found.push([element.name, element.value]);
            }
            element.children.forEach(walk);
        };
        walk(this);

        return found;
    }

    /**
     * The element as a string, for comparing a page against itself. Attribute
     * names are SORTED, because the order a property happened to be assigned
     * in is an artefact of this stub and not a difference in the page.
     */
    snapshot() {
        const attributes = {};
        Object.keys(this.attributes).sort().forEach((key) => {
            attributes[key] = this.attributes[key];
        });

        return JSON.stringify({
            tag: this.tagName,
            attributes: attributes,
            hidden: this.hidden,
            text: this.textContent,
            children: this.children.map((child) => JSON.parse(child.snapshot())),
        });
    }
}

/**
 * One `.ad-field` as templates/admin/_field.html.twig renders a searchable
 * select: the label, the marked wrapper around the select, its options, and
 * the `d-<name>` description block holding the help text.
 */
function form(options) {
    const settings = Object.assign({
        name: 'parent',
        label: 'Parent',
        job: 'parent',
        exclude: '9',
        required: false,
        value: '45',
        choices: [['45', 'Brand - Bramble Hill (b006q2x0)'], ['43', 'Series - Series 1 (b0000sr1)']],
        disabled: false,
    }, options || {});

    const root = new El('form');
    const field = root.append(new El('div'));
    field.className = 'ad-field';

    const wrap = field.append(new El('div'));
    wrap.className = 'ad-select-wrap';
    wrap.setAttribute('data-admin-picker', settings.job);
    wrap.setAttribute('data-admin-picker-label', settings.label);
    if (settings.exclude) {
        wrap.setAttribute('data-admin-picker-exclude', settings.exclude);
    }
    if (settings.required) {
        wrap.setAttribute('data-admin-picker-required', '1');
    }

    const select = wrap.append(new El('select'));
    select.className = 'ad-select';
    select.id = 'f-' + settings.name;
    select.name = settings.name;
    select.value = settings.value;
    select.disabled = settings.disabled;
    if (!settings.required) {
        const none = select.append(new El('option'));
        none.value = '';
        none.textContent = '- none -';
    }
    settings.choices.forEach(([value, text]) => {
        const option = select.append(new El('option'));
        option.value = value;
        option.textContent = text;
    });

    const described = field.append(new El('div'));
    described.id = 'd-' + settings.name;
    const help = described.append(new El('p'));
    help.className = 'ad-field__help';
    help.textContent = 'Where this sits in the tree.';

    const doc = {
        getElementById: (id) => root.find((element) => element.id === id),
        createElement: (tag) => new El(tag),
    };

    return { root, field, wrap, select, help, doc };
}

// =============================================================================
// The contract
// =============================================================================

test('before anything happens, the select is what submits', () => {
    const page = form();

    assert.deepStrictEqual(page.root.submitted(), [['parent', '45']]);
});

test('after the takeover, exactly one element submits, and it is the hidden input', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    // ONE pair, not two: a hidden input and a still-named select would post
    // two values under one name and the server would read whichever came
    // last.
    assert.deepStrictEqual(page.root.submitted(), [['parent', '45']]);
    assert.strictEqual(field.store.tagName, 'INPUT');
    assert.strictEqual(field.store.attributes.type, 'hidden');
    assert.strictEqual(page.select.name, '');
    assert.strictEqual(field.store.parentNode, page.field);
});

test('the select keeps its options and its value, and is hidden rather than removed', () => {
    const page = form();
    takeOver(page.wrap, page.doc);

    assert.strictEqual(page.wrap.hidden, true);
    assert.strictEqual(page.wrap.parentNode, page.field, 'the wrapper is still in the form');
    assert.strictEqual(page.select.value, '45');
    assert.strictEqual(page.select.children.length, 3, 'none + two choices');
});

test('the error summary anchor moves to the mount, so #f-name still lands on a control', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    assert.strictEqual(field.mount.id, 'f-parent');
    assert.strictEqual(page.select.id, '', 'two elements with one id is the bug this avoids');
});

test('the help text the server wrote is shown once, by the picker', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    assert.strictEqual(field.help, 'Where this sits in the tree.');
    assert.strictEqual(page.help.hidden, true);
});

test('the wrapper carries the job, the label and the exclusion through', () => {
    const page = form({ job: 'picture', label: 'Image', exclude: '', required: true });
    const field = takeOver(page.wrap, page.doc);

    assert.strictEqual(field.job, 'picture');
    assert.strictEqual(field.label, 'Image');
    assert.strictEqual(field.exclude, '');
    assert.strictEqual(field.required, true);
});

test('choosing writes the id where the form will post it', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    field.set('43');

    assert.deepStrictEqual(page.root.submitted(), [['parent', '43']]);
    assert.strictEqual(page.select.value, '43', 'so the full list agrees if it is shown');
});

test('clearing a value posts the empty string, which is what "- none -" posts', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    field.set('');

    assert.deepStrictEqual(page.root.submitted(), [['parent', '']]);
});

test('the options are the allow-list: labelOf answers only for what the field accepts', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    assert.strictEqual(field.labelOf('45'), 'Brand - Bramble Hill (b006q2x0)');
    // 9 is the episode being edited. `for=parent` cannot offer it - the
    // server excludes its subtree - but if anything ever did, this is where it
    // is refused, before a submit rather than after one.
    assert.strictEqual(field.labelOf('9'), '');
    assert.strictEqual(field.labelOf('999'), '');
});

test('REVERT RESTORES THE PAGE THE SERVER SENT, byte for byte', () => {
    const page = form();
    const before = page.root.snapshot();

    const field = takeOver(page.wrap, page.doc);
    field.set('43');
    assert.notStrictEqual(page.root.snapshot(), before, 'the takeover did change the page');

    field.revert();

    // The select's VALUE is deliberately not reset: the author chose it, and
    // "show me the full list" must show the choice they just made. So the
    // comparison is against the page with that one value changed - which is
    // exactly what moving the mouse over the dropdown would have done.
    const expected = form({ value: '43' }).root.snapshot();
    assert.strictEqual(page.root.snapshot(), expected);
    assert.deepStrictEqual(page.root.submitted(), [['parent', '43']]);
});

test('revert is idempotent, because the failure path and the button both use it', () => {
    const page = form();
    const field = takeOver(page.wrap, page.doc);

    field.revert();
    field.revert();

    assert.deepStrictEqual(page.root.submitted(), [['parent', '45']]);
    assert.strictEqual(page.wrap.hidden, false);
    assert.strictEqual(page.select.id, 'f-parent');
});

test('a disabled select is left alone: the server said it cannot be changed here', () => {
    const page = form({ disabled: true });
    const before = page.root.snapshot();

    assert.strictEqual(takeOver(page.wrap, page.doc), null);
    assert.strictEqual(page.root.snapshot(), before);
});

test('a select with no name is left alone: there is nothing to take over', () => {
    const page = form();
    page.select.name = '';
    const before = page.root.snapshot();

    assert.strictEqual(takeOver(page.wrap, page.doc), null);
    assert.strictEqual(page.root.snapshot(), before);
});

test('a field with no help text does not invent one', () => {
    const page = form();
    page.help.parentNode.removeChild(page.help);
    const field = takeOver(page.wrap, page.doc);

    assert.strictEqual(field.help, '');
});

// =============================================================================
// WHERE A DRAGGED THING LANDS
// =============================================================================
//
// One function, used by the page's own featured-item cards
// (regions.js -> dragorder.js `orderable`) and by every ordered list in a
// panel (Ordered.jsx). The case worth testing is the one that is easy to get
// wrong: when the row being moved started ABOVE the row it is dropped on, the
// target's index has already shifted by the time it is removed - and getting
// that wrong makes dragging down by one appear to do nothing.

test('dropping on the upper half of a row puts it before that row', () => {
    assert.deepStrictEqual(reordered(['a', 'b', 'c', 'd'], 'd', 'b', false), ['a', 'd', 'b', 'c']);
});

test('dropping on the lower half of a row puts it after that row', () => {
    assert.deepStrictEqual(reordered(['a', 'b', 'c', 'd'], 'a', 'c', true), ['b', 'c', 'a', 'd']);
});

test('MOVING DOWN BY ONE actually moves it, which is the off-by-one', () => {
    // 'a' dropped on the lower half of 'b'. Naively this is "insert at index
    // of b, plus one" = index 2 of the ORIGINAL list, which after removing
    // 'a' is where 'c' now is - and the result would be ['b', 'a', 'c', 'd']
    // only by luck. The list below is what it must be.
    assert.deepStrictEqual(reordered(['a', 'b', 'c', 'd'], 'a', 'b', true), ['b', 'a', 'c', 'd']);
});

test('moving up by one moves it', () => {
    assert.deepStrictEqual(reordered(['a', 'b', 'c', 'd'], 'b', 'a', false), ['b', 'a', 'c', 'd']);
});

test('dropping something on itself changes nothing, and does not lose it', () => {
    assert.deepStrictEqual(reordered(['a', 'b', 'c'], 'b', 'b', true), ['a', 'b', 'c']);
});

test('a key that is not in the list changes nothing', () => {
    assert.deepStrictEqual(reordered(['a', 'b'], 'z', 'a', false), ['a', 'b']);
    assert.deepStrictEqual(reordered(['a', 'b'], 'a', 'z', false), ['a', 'b']);
});

test('the list is never shortened, whatever is dropped where', () => {
    const keys = ['1', '2', '3', '4', '5'];
    keys.forEach((moving) => {
        keys.forEach((target) => {
            [true, false].forEach((after) => {
                const next = reordered(keys, moving, target, after);
                assert.strictEqual(next.length, keys.length, moving + '->' + target);
                assert.deepStrictEqual(next.slice().sort(), keys.slice().sort());
            });
        });
    });
});

test('it does not mutate the order it was given', () => {
    const keys = ['a', 'b', 'c'];
    reordered(keys, 'a', 'c', true);
    assert.deepStrictEqual(keys, ['a', 'b', 'c']);
});

// =============================================================================

if (failures.length) {
    failures.forEach(({ name, error }) => {
        console.error('FAIL  ' + name);
        console.error('      ' + error.message);
    });
}
console.log(passed + ' passed, ' + failures.length + ' failed.');
process.exit(failures.length ? 1 : 0);
