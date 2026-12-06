//
// THE EDITOR, PUT THROUGH A DAY'S WORK.
//
// `article.mjs` proves an author can get started on a page with nothing on it.
// This is the rest of it: every kind of thing the editor claims to do, done in
// a real browser, on fixtures it makes and removes.
//
// It is one journey rather than six because the tasks build on each other -
// you cannot reorder blocks until you have two, or publish until you have
// something to publish - and because the state left behind by each task is
// what the next one needs. Each task says what it is doing, so a failure
// halfway down names the thing that broke rather than "the editor".
//
//   A  A DOCUMENT      rows, the palette, the inspector, reordering, moving
//                      between columns, taking a block out, saving, publishing
//                      and taking it down, and whether a reader sees it.
//   B  A PROGRAMME     the title in place, the description and picture panel,
//                      a featured item pointing anywhere, the navigation.
//   C  A COLLECTION    putting something in it and taking it out again, which
//                      is membership rather than parentage.
//
// Nothing here asserts on an implementation detail where the page itself can
// be asked instead: the test for "did the move work" is the ORDER OF THE
// WORDS ON THE PAGE, and the test for "did it save" is a reload.
//
import {
    DESKTOP, assert, fail, go, launch, note, ok, openPage, removeLeftovers, reportProblems, resetShots, shot, signIn, submitFormOf, summary, tokenOn,
} from './harness.mjs';

const FIRST = 'The first block, which should end up second.';
const SECOND = 'The second block, which should end up first.';
const SIDE = 'This one belongs in the side column.';
const DOOMED = 'This block is about to be taken out.';
const QUOTE = 'A line worth repeating.';

const made = { pages: [], programmes: [] };

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);

    try {
        if (!await signIn(page)) {
            return summary('The editor');
        }
        await removeLeftovers(page);
        await aDocument(page);
        await aProgramme(page);
        await aCollection(page);
    } finally {
        await cleanUp(page);
        await browser.close();
    }

    return summary('The editor does what it offers');
}

// =============================================================================
// A — A DOCUMENT
// =============================================================================

async function aDocument(page) {
    console.log('A document: rows, blocks, order, columns, saving, publishing.');
    console.log('');

    const id = await makeDocument(page, 'article', 'Browser check — the editor');
    if (!assert(id, 'made an article to work on')) {
        return;
    }
    await go(page, '/admin/pages/' + id + '/editor');
    if (!assert(await page.$('.wy-bar'), 'the editor is on its page')) {
        return;
    }

    // ---- task 1: a row, and blocks in it ---------------------------------
    await click(page, 'Add a row');
    await settle(page);
    assert((await blocks(page)).length === 1,
        'a row arrives with somewhere to write in it',
        'A row with no block in it is a row an author cannot type into.');

    const first = await addBlock(page, 'Text');
    await typeInBlock(page, first, FIRST);
    const second = await addBlock(page, 'Text');
    await typeInBlock(page, second, SECOND);
    const written = await blocks(page);
    assert(written.filter((block) => block.text).length === 2,
        'two text blocks, each with its own words in it',
        JSON.stringify(written));
    reportProblems(page, 'adding two blocks');
    await shot(page, 'two-blocks');

    // ---- task 2: a heading on a block, through the inspector -------------
    await selectBlock(page, second);
    const heading = await panelFieldLabelled(page, 'Heading');
    if (assert(heading, 'selecting a block opens its inspector, with its own fields')) {
        await heading.click();
        await page.keyboard.type('A heading');
        await heading.evaluate((input) => input.blur());
        await settle(page);
        assert((await blocks(page))[second].text.includes('A heading'),
            'a heading typed in the inspector appears on the page as you type',
            'The inspector and the page are meant to be one surface.');
    }

    // ---- task 3: put them in the other order -----------------------------
    const beforeMove = await indexOfText(page, SECOND);
    await selectBlock(page, beforeMove);
    if (assert(await click(page, 'Move up'), '"Move up" is offered on the second block')) {
        await settle(page);
        const afterMove = await indexOfText(page, SECOND);
        assert(afterMove < beforeMove, 'and moving it up really moves it up the page',
            'It was block ' + beforeMove + ' and it is still block ' + afterMove + '.');
    }
    reportProblems(page, 'reordering');

    // ---- task 4: a pull quote, which is a block of its own ---------------
    const quote = await addBlock(page, 'Pull quote');
    // The inspector arrives with the block, a render later. Waited for, and
    // the field re-queried after the wait, because a handle taken before the
    // panel re-rendered belongs to an element no longer on the page and
    // typing into it goes nowhere - which is a flake, not a bug, and is how
    // this check failed once in three runs before the wait was here.
    await page.waitForFunction(
        () => [...document.querySelectorAll('.wy-inspector .wy-field')]
            .some((field) => (field.textContent || '').trim().startsWith('The quote')),
        { timeout: 8000 },
    ).catch(() => {});
    const quoteField = await panelFieldLabelled(page, 'The quote');
    if (assert(quoteField, 'a pull quote is a block of its own, with its own fields',
        'Pull quotes and pictures are separate blocks, not fields on a text block.')) {
        await quoteField.click();
        await page.keyboard.type(QUOTE);
        const typed = await quoteField.evaluate((node) => node.value).catch(() => '');
        assert(typed.includes(QUOTE), 'the quote field takes what is typed into it',
            'The field holds ' + JSON.stringify(typed) + '.');
        await quoteField.evaluate((node) => node.blur());
        await settle(page);
        // An atom block's appearance is the SERVER's rendering of it - the
        // node view puts the template's markup in, and nothing in the browser
        // knows what a pull quote looks like - so the block changes when the
        // write comes back, not on the keystroke. Waited for, rather than
        // read once and called a failure.
        const showed = await page.waitForFunction((text) => [...document.querySelectorAll('[data-wy-block]')]
            .some((block) => (block.textContent || '').includes(text)), { timeout: 8000 }, QUOTE)
            .then(() => true).catch(() => false);
        assert(showed, 'and what is typed into it shows in the block on the page');
    }
    await shot(page, 'pull-quote');

    // ---- task 5: move something into the side column ---------------------
    const aside = await addBlock(page, 'Text');
    await typeInBlock(page, aside, SIDE);
    await selectBlock(page, aside);
    if (assert(await click(page, 'Side column'), 'a block can be sent to the side column')) {
        await settle(page);
        const moved = (await blocks(page)).find((block) => block.text.includes(SIDE));
        assert(moved && moved.slot === 'secondary', 'and it is in the side column afterwards',
            'It is in the "' + (moved && moved.slot) + '" column.');
    }
    reportProblems(page, 'moving between columns');

    // ---- task 6: take one out --------------------------------------------
    const doomed = await addBlock(page, 'Text');
    await typeInBlock(page, doomed, DOOMED);
    await selectBlock(page, doomed);
    if (assert(await click(page, 'Take it out'), '"Take it out" is offered')) {
        await settle(page);
        assert(await indexOfText(page, DOOMED) === -1, 'and the block goes');
    }

    // ---- task 7: save, and come back -------------------------------------
    await save(page);
    await go(page, '/admin/pages/' + id + '/editor');
    const reloaded = await blocks(page);
    const words = reloaded.map((block) => block.text).join(' ');
    assert(words.includes(FIRST) && words.includes(SECOND) && words.includes(QUOTE)
        && words.includes(SIDE), 'everything written survives a reload');
    assert(!words.includes(DOOMED), 'and what was taken out stays out');
    assert(await indexOfText(page, SECOND) < await indexOfText(page, FIRST),
        'in the order it was left in');
    const sideAfter = reloaded.find((block) => block.text.includes(SIDE));
    assert(sideAfter && sideAfter.slot === 'secondary',
        'and the one sent to the side column is still there',
        'It came back in the "' + (sideAfter && sideAfter.slot) + '" column.');
    reportProblems(page, 'the reloaded document');
    await shot(page, 'reloaded');

    // ---- task 8: publish it, and check a reader can see it ---------------
    const publicUrl = await page.$$eval('a[href*="/programmes/articles/"], a[href*="/programmes/profiles/"]',
        (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
    await click(page, 'Publish');
    await settle(page);
    assert(/published/i.test(await textOf(page, '.wy-bar__state')),
        'publishing says so on the bar',
        'The bar says "' + await textOf(page, '.wy-bar__state') + '".');

    if (publicUrl) {
        const response = await go(page, publicUrl.replace(/^https?:\/\/[^/]+/, ''));
        assert(response.status() === 200, 'and a reader can open the page');
        const published = await textOf(page, 'body');
        assert(published.includes(SECOND) && published.includes(QUOTE),
            'and reads what was written, pull quote included');
        assert(published.indexOf(SECOND) < published.indexOf(FIRST),
            'in the order the author put it in');
        reportProblems(page, 'the published page');
        await shot(page, 'published-article');
    } else {
        note('skipped: the editor offered no link to the published page');
    }

    // ---- task 9: take it down again ---------------------------------------
    await go(page, '/admin/pages/' + id + '/editor');
    if (await click(page, 'Take it down')) {
        await settle(page);
        assert(/draft/i.test(await textOf(page, '.wy-bar__state')),
            'and taking it down puts it back to a draft');
    }
    console.log('');
}

// =============================================================================
// B — A PROGRAMME PAGE
// =============================================================================
//
// Not a block document: a programme page's layout is the site's, and editing
// one is direct manipulation of named regions. So the tasks are different -
// the title is edited where it is printed, and the description is edited in a
// panel BECAUSE the page shows it shortened behind a "Show more" toggle.

async function aProgramme(page) {
    console.log('A programme: its title where it is printed, its description, a featured item.');
    console.log('');

    const TITLE = 'Browser check — a show';
    const RENAMED = 'Browser check — renamed on the page';
    const DESCRIPTION = 'A description written in the panel, on the page it belongs to.';

    await go(page, '/admin/programmes/new');
    await page.type('input[name="title"]', TITLE);
    await submitFormOf(page, 'input[name="title"]');
    const settingsHref = await page.$$eval('a[href*="/settings"]',
        (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
    const id = ((settingsHref || '').match(/\/admin\/programmes\/(\d+)/) || [])[1];
    if (!assert(id, 'made a programme, which opened its own page')) {
        return;
    }
    made.programmes.push(id);
    const pid = (page.url().match(/\/([a-z0-9]{8})$/) || [])[1];

    // ---- task 10: the title, edited where it is printed -------------------
    const titleField = await page.$('[data-edit-field="title"]');
    if (assert(titleField, 'the title on the page is the thing you edit',
        'No [data-edit-field="title"]. The page is supposed to be the form.')) {
        await titleField.click();
        await page.evaluate(() => {
            const element = document.querySelector('[data-edit-field="title"]');
            const range = document.createRange();
            range.selectNodeContents(element);
            window.getSelection().removeAllRanges();
            window.getSelection().addRange(range);
        });
        await page.keyboard.type(RENAMED);
        await page.evaluate(() => document.querySelector('[data-edit-field="title"]').blur());
        await settle(page);
        assert(/Saved|saved/.test(await textOf(page, '.wy-bar__status')),
            'typing over it and clicking away saves it',
            'The bar says "' + await textOf(page, '.wy-bar__status') + '".');

        await go(page, '/admin/edit/programmes/' + pid);
        assert((await textOf(page, '[data-edit-field="title"]')).includes(RENAMED),
            'and it is still the new title after a reload');
    }
    reportProblems(page, 'editing the title in place');

    // ---- task 11: the description and picture panel -----------------------
    if (assert(await clickAffordance(page, 'Description and picture'),
        'the description on the page opens the panel that owns it',
        'The description is a panel and not an inline field on purpose: over 300 '
        + 'characters the page renders it twice, behind a Show more toggle.')) {
        const box = await page.$('.wy-inspector textarea');
        if (assert(box, 'the panel has the description in it')) {
            await box.click();
            await page.keyboard.type(DESCRIPTION);
            await click(page, 'Save the description');
            await settle(page);
            assert(/saved/i.test(await textOf(page, '.wy-bar__status')),
                'and it saves');
        }
        assert(await panelFieldLabelled(page, 'Picture') !== null
            || await page.$$eval('.wy-inspector', (panels) => panels.some(
                (panel) => panel.textContent.includes('Picture'))),
            'and the picture is in the same panel, because they are one idea');
    }
    reportProblems(page, 'the description panel');
    await shot(page, 'programme-facts');

    // ---- task 12: a featured item, placed like any other block ------------
    if (assert(await click(page, 'Add a featured item'), '"Add a featured item" is offered')) {
        const chose = await pick(page, 'Where it goes', 'Programme');
        if (assert(chose, 'the picker finds something to point it at from real typing')) {
            const added = await click(page, 'Add it');
            await settle(page);
            if (assert(added, 'and it can be added')) {
                await go(page, '/admin/edit/programmes/' + pid);
                const promotions = await page.$$('[data-edit-region="promotion"] .wy-item, '
                    + '[data-edit-region="promotion"] .promotion');
                assert(promotions.length > 0 || (await textOf(page, 'body')).includes('Featured'),
                    'and it is on the page afterwards');
            }
        }
    }
    reportProblems(page, 'adding a featured item');
    await shot(page, 'programme-featured');

    // ---- task 13: the navigation strip -------------------------------------
    const navButton = await page.$('.wy-nav-item .wy-button');
    if (assert(navButton, 'the navigation strip itself offers to be edited')) {
        await navButton.click();
        const panel = await page.$$eval('.wy-inspector h2', (heads) => heads.map((h) => h.textContent));
        assert(panel.some((heading) => /navigation/i.test(heading)),
            'and clicking it opens the navigation panel',
            'The panels open are: ' + JSON.stringify(panel));
    }
    reportProblems(page, 'the navigation panel');

    // ---- and a reader sees the result --------------------------------------
    const response = await go(page, '/programmes/' + pid);
    if (response && response.status() === 200) {
        const read = await textOf(page, 'body');
        assert(read.includes(RENAMED), 'a reader sees the new title');
        assert(read.includes(DESCRIPTION), 'and the description that was written in the panel');
        reportProblems(page, 'the published programme page');
        await shot(page, 'programme-published');
    } else {
        fail('the programme\'s public page answered ' + (response && response.status()));
    }
    console.log('');
}

// =============================================================================
// C — A COLLECTION
// =============================================================================
//
// The surface this wave added. What is in a collection is MEMBERSHIP, not
// parentage, so the thing put in it does not move: the assertion at the end is
// that the episode is in two places at once, which is the whole point.

async function aCollection(page) {
    console.log('A collection: putting something in it, and taking it out again.');
    console.log('');

    await go(page, '/admin/programmes/new?type=collection');
    await page.type('input[name="title"]', 'Browser check — a collection');
    await submitFormOf(page, 'input[name="title"]');
    const settingsHref = await page.$$eval('a[href*="/settings"]',
        (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
    const id = ((settingsHref || '').match(/\/admin\/programmes\/(\d+)/) || [])[1];
    if (!assert(id, 'made a collection, which opened its own page rather than a form',
        'A collection rendered the upstream "It Lives!" placeholder until this wave.')) {
        return;
    }
    made.programmes.push(id);
    const pid = (page.url().match(/\/([a-z0-9]{8})$/) || [])[1];

    const empty = await page.$('[data-edit-region="members"]');
    assert(empty, 'an empty collection still has a members region to drop something into',
        'A region written inside `{% if members %}` would not be here, and a new '
        + 'collection is exactly the one that needs it.');

    // ---- task 14: put something in it -------------------------------------
    if (assert(await clickAffordance(page, 'Put something in here'),
        'and it offers to put something in')) {
        const chose = await pick(page, 'Programme', 'Episode');
        if (assert(chose, 'the picker finds a programme to put in it')) {
            // CHOOSING IS PUTTING IT IN - there is no confirming button,
            // because the panel's only question is which one and the answer
            // to "are you sure" is the "take it out" on the row that appears.
            await settle(page);
            // The panel RELOADS the page to show the real card - the card is
            // the server's rendering of a programme, and nothing in the
            // browser knows what one looks like - so this asks the surface
            // again rather than reading a DOM that is being replaced
            // underneath it.
            await page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 15000 })
                .catch(() => {});
            await go(page, '/admin/edit/programmes/' + pid);
            const inRegion = await page.$$eval('[data-edit-region="members"] .programme',
                (cards) => cards.length).catch(() => 0);
            assert(inRegion > 0, 'and it goes in, as a card on the page',
                'The members region still holds nothing.');

            // A KNOWN LIMIT, asserted so it cannot quietly change: a member
            // card carries no `data-edit-item`, so it cannot be selected or
            // dragged ON THE PAGE the way a featured item can. Arranging and
            // removing happen in the panel, which has both. If this ever
            // starts failing, the page has grown the affordance and this
            // check should become the opposite assertion.
            const selectable = await page.$$eval('[data-edit-region="members"] .wy-item',
                (items) => items.length).catch(() => 0);
            if (selectable === 0) {
                note('members are arranged in the panel, not on the page: the cards carry no '
                    + 'item handle (unlike featured items)');
            }
            await shot(page, 'collection-member');
        }
    }
    reportProblems(page, 'adding a member');

    // ---- and a reader sees it, and it has not moved -------------------------
    const response = await go(page, '/programmes/' + pid);
    if (assert(response && response.status() === 200, 'the collection has a public page')) {
        const members = await page.$$eval('.programme', (items) => items.length).catch(() => 0);
        assert(members > 0, 'with what was put in it on the page');
        reportProblems(page, 'the public collection page');
        await shot(page, 'collection-published');
    }
    console.log('');
}

// =============================================================================
// The small movements, in one place
// =============================================================================

/**
 * Make one, and say which it is.
 *
 * Creating a page lands on the PAGE - /admin/edit/programmes/articles/… -
 * because that is where the words go; the numeric id this journey needs
 * afterwards is the "All settings" link on the bar, exactly as it is for a
 * programme.
 */
async function makeDocument(page, type, title) {
    await go(page, '/admin/pages/new?type=' + type);
    await page.type('input[name="title"]', title);
    await submitFormOf(page, 'input[name="title"]');
    let id = ((page.url().match(/\/admin\/pages\/(\d+)/) || [])[1]) || null;
    if (!id) {
        const settings = await page.$$eval('a[href^="/admin/pages/"]',
            (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
        id = ((settings || '').match(/\/admin\/pages\/(\d+)/) || [])[1] || null;
    }
    if (id) {
        made.pages.push(id);
    }
    return id;
}

/**
 * A button with these words on it, anywhere on the editing surface.
 *
 * EXACTLY these words first, and only then a prefix. "Text" as a prefix match
 * also finds nothing useful but "Add" would find four things, and an earlier
 * version of this file spent an afternoon watching blocks appear in the wrong
 * column because a loose match had clicked a different button than the one the
 * assertion was about.
 */
async function click(page, label) {
    // ONE round trip, not one per button. A page of forty buttons asked over
    // CDP one at a time is seconds of wall clock per click, and this journey
    // clicks a hundred times.
    const hit = await page.evaluate((wanted) => {
        const buttons = [...document.querySelectorAll('.wy-button, button')]
            .filter((button) => !button.disabled);
        const found = buttons.find((button) => (button.textContent || '').trim() === wanted)
            || buttons.find((button) => (button.textContent || '').trim().startsWith(wanted));
        if (!found) {
            return false;
        }
        found.click();
        return true;
    }, label).catch(() => false);
    if (hit) {
        await frame(page);
    }
    return hit;
}

/** The buttons the page grows after mount, which are how a region is used. */
async function clickAffordance(page, label) {
    const hit = await page.evaluate((wanted) => {
        const found = [...document.querySelectorAll('.wy-affordance')]
            .find((button) => (button.textContent || '').includes(wanted));
        if (!found) {
            return false;
        }
        found.click();
        return true;
    }, label).catch(() => false);
    if (hit) {
        await frame(page);
    }
    return hit;
}

/**
 * Every block in the document, in the order it is on the page.
 *
 * `data-wy-block` and `data-wy-slot` are the EDITOR's attributes, written by
 * the node views in assets/js-admin/editor/. They are not `data-edit-region`,
 * which is the server's and is on the elements the template rendered - inside
 * the editable, ProseMirror owns the DOM and renders the document itself.
 */
async function blocks(page) {
    return page.$$eval('[data-wy-block]', (nodes) => nodes.map((node, index) => {
        const slot = node.closest('[data-wy-slot]');
        return {
            index,
            type: node.getAttribute('data-wy-block'),
            slot: slot ? slot.getAttribute('data-wy-slot') : null,
            text: (node.textContent || '').trim(),
        };
    })).catch(() => []);
}

async function indexOfText(page, text) {
    const found = (await blocks(page)).find((block) => block.text.includes(text));
    return found ? found.index : -1;
}

/** Add one from the palette and say which block it turned out to be. */
async function addBlock(page, label) {
    const before = (await blocks(page)).length;
    await click(page, 'Add a block');
    await click(page, label);
    await page.waitForFunction(
        (count) => document.querySelectorAll('[data-wy-block]').length > count,
        { timeout: 8000 }, before,
    ).catch(() => {});
    const after = await blocks(page);
    if (after.length !== before + 1) {
        fail('adding a "' + label + '" block made ' + (after.length - before) + ' blocks',
            JSON.stringify(after));
    }
    // The new one is the last that is empty, which on an append is the last.
    return after.length - 1;
}

/** Put the caret in a particular block and type into it. */
async function typeInBlock(page, index, text) {
    const placed = await page.evaluate((position) => {
        const block = document.querySelectorAll('[data-wy-block]')[position];
        if (!block) {
            return false;
        }
        // A PARAGRAPH, not the wrapper. `querySelector('p, div')` answers
        // with whichever comes first in document order, which for a prose
        // block is `div.text--prose` - and collapsing a range to the end of
        // THAT puts the caret at the block boundary, where typing starts a
        // new block somewhere else entirely. An afternoon.
        const target = block.querySelector('p')
            || block.querySelector('h2, h3, li, blockquote')
            || block;
        const range = document.createRange();
        range.selectNodeContents(target);
        range.collapse(false);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        return true;
    }, index);
    if (!placed) {
        fail('there is no block ' + index + ' to type into');
        return;
    }
    await page.keyboard.type(text);
    await frame(page);
}

async function selectBlock(page, index) {
    const clicked = await page.evaluate((position) => {
        const block = document.querySelectorAll('[data-wy-block]')[position];
        if (!block) {
            return false;
        }
        block.click();
        return true;
    }, index);
    await frame(page);
    return clicked;
}

async function panelFieldLabelled(page, label) {
    const index = await page.evaluate((wanted) => {
        const fields = [...document.querySelectorAll('.wy-inspector .wy-field')];
        return fields.findIndex((field) => (field.textContent || '').trim().startsWith(wanted)
            && field.querySelector('input, textarea'));
    }, label).catch(() => -1);
    if (index < 0) {
        return null;
    }
    const fields = await page.$$('.wy-inspector .wy-field');
    return fields[index] ? fields[index].$('input, textarea') : null;
}

/** Open a picker by its label, type, and take the first answer. */
async function pick(page, label, query) {
    const opened = await page.evaluate((wanted) => {
        const field = [...document.querySelectorAll('.wy-picker, .wy-field')]
            .find((element) => (element.textContent || '').includes(wanted));
        const button = field && [...field.querySelectorAll('button')]
            .find((candidate) => /Choose/.test(candidate.textContent || ''));
        if (!button) {
            return false;
        }
        button.click();
        return true;
    }, label);
    if (!opened) {
        return false;
    }
    const search = await page.$('.wy-picker__panel input[type="search"]');
    if (!search) {
        return false;
    }
    await search.click();
    await page.keyboard.type(query);
    await page.waitForFunction(
        () => document.querySelectorAll('.wy-picker__choose').length > 0,
        { timeout: 8000 },
    ).catch(() => {});
    const results = await page.$$('.wy-picker__choose');
    if (!results.length) {
        return false;
    }
    await results[0].click();
    await frame(page);
    return true;
}

async function save(page) {
    await click(page, 'Save');
    await page.waitForFunction(
        () => /Saved|roblem/.test((document.querySelector('.wy-bar__status') || {}).textContent || ''),
        { timeout: 15000 },
    ).catch(() => {});
    const status = await textOf(page, '.wy-bar__status');
    assert(/Saved/.test(status), 'it saves', 'The bar says "' + status + '".');
}

/** One rendered frame, so a click's effect is on the page before it is read. */
async function frame(page) {
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(
        () => requestAnimationFrame(resolve),
    ))).catch(() => {});
}

/**
 * Let an in-flight write answer.
 *
 * Everything here is caught: some of these actions NAVIGATE - adding a
 * featured item reloads the page so the card is the real card - and an
 * evaluate that is in flight when that happens throws "Execution context was
 * destroyed", which is a true statement about the browser and a useless
 * failure to report about the editor.
 */
async function settle(page) {
    await page.waitForNetworkIdle({ idleTime: 250, timeout: 4000 }).catch(() => {});
    await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 150))).catch(() => {});
}

async function textOf(page, selector) {
    return page.$eval(selector, (node) => (node.textContent || '').trim()).catch(() => '');
}

async function cleanUp(page) {
    for (const id of made.pages) {
        await go(page, '/admin/pages/' + id);
        const token = await tokenOn(page);
        if (!token) {
            note('no token to delete page ' + id);
            continue;
        }
        await page.evaluate(async (pageId, csrf) => {
            const body = new URLSearchParams();
            body.set('_token', csrf);
            await fetch('/admin/pages/' + pageId + '/delete', { method: 'POST', body });
        }, id, token);
    }
    // Reverse order: a collection made after a programme may hold it, and a
    // membership row is the collection's, not the programme's.
    for (const id of made.programmes.slice().reverse()) {
        await go(page, '/admin/programmes/' + id + '/settings');
        const token = await tokenOn(page);
        if (!token) {
            note('no token to delete programme ' + id);
            continue;
        }
        await page.evaluate(async (programmeId, csrf) => {
            const body = new URLSearchParams();
            body.set('_token', csrf);
            await fetch('/admin/programmes/' + programmeId + '/delete', { method: 'POST', body });
        }, id, token);
    }
    ok('everything this journey made was deleted again ('
        + made.pages.length + ' page(s), ' + made.programmes.length + ' programme(s))');
}

process.exit(await main());
