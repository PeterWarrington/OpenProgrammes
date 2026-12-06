//
// AUTHOR A PAGE THAT STARTS WITH NOTHING ON IT.
//
// Journey 2 of docs/browser-testing.md, and the one the project most needed:
// `local/bin/wysiwyg-blank-page.sh` proves the MOUNT POINT is on a blank
// article's editing surface, and `tests/js/document-model.test.js` proves the
// MODEL inserts at position 0 when there is nothing to insert after. Neither
// can press the button. The link between them - does clicking "Add a row" on a
// page with nothing on it actually add one - has only ever been inferred, and
// the bug it is standing in for (a region inside `{% if %}`, so no editor at
// all) was found by the user, by eye, twice.
//
// It makes its own article, does the whole first-five-minutes of authoring in
// a real browser, and deletes it again, so it can be run on any installation
// without leaving anything behind.
//
import {
    DESKTOP, assert, fail, go, launch, note, ok, openPage, removeLeftovers, reportProblems, resetShots, shot, signIn, submitFormOf, summary, tokenOn,
} from './harness.mjs';

const TITLE = 'Browser check — authoring';

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);
    let pageId = null;

    try {
        if (!await signIn(page)) {
            return summary('Authoring a blank page');
        }
        await removeLeftovers(page);

        // ---- make one ----------------------------------------------------
        await go(page, '/admin/pages/new?type=article');
        await page.type('input[name="title"]', TITLE);
        await submitFormOf(page, 'input[name="title"]');
        // Creating a page lands on the PAGE now, not on the settings form,
        // so the numeric id comes off the bar's "All settings" link.
        let match = page.url().match(/\/admin\/pages\/(\d+)/);
        if (!match) {
            const settings = await page.$$eval('a[href^="/admin/pages/"]',
                (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
            match = (settings || '').match(/\/admin\/pages\/(\d+)/);
        }
        pageId = match ? match[1] : null;
        if (!assert(pageId, 'made a blank article through the real admin form',
            'Landed on ' + page.url())) {
            return summary('Authoring a blank page');
        }

        // ---- open it ------------------------------------------------------
        await go(page, '/admin/pages/' + pageId + '/editor');
        reportProblems(page, 'the editing surface');

        const mounted = await page.$('.wy-bar') !== null;
        assert(mounted, 'the editor mounted on a page with nothing on it',
            'No .wy-bar, so Surface.jsx did not render: the bundle threw, or the '
            + 'mount point is missing. Run local/bin/wysiwyg-blank-page.sh to tell '
            + 'those two apart.');
        if (!mounted) {
            await shot(page, 'editor-did-not-mount');
            return summary('Authoring a blank page');
        }
        await shot(page, 'blank-article');

        // ---- add a row ------------------------------------------------------
        const addRow = await buttonSaying(page, 'Add a row');
        if (!assert(addRow, '"Add a row" is offered')) {
            return summary('Authoring a blank page');
        }
        const rowDisabled = await addRow.evaluate((button) => button.disabled);
        assert(!rowDisabled, '"Add a row" is not disabled on a blank article',
            'It is disabled, which means the editor does not believe this is an '
            + 'article - `editor.isArticle` is false, so the document never loaded.');
        await addRow.click();
        await page.waitForFunction(
            () => /Unsaved/.test(document.querySelector('.wy-bar__status').textContent),
            { timeout: 5000 },
        ).catch(() => {});
        const dirty = await statusText(page);
        assert(/Unsaved/.test(dirty), 'clicking it changed the document',
            'The status bar says "' + dirty + '". The click did nothing, which is '
            + 'what an empty document used to do.');
        reportProblems(page, 'adding a row');

        // ---- put something in it ----------------------------------------
        await (await buttonSaying(page, 'Add a block')).click();
        const palette = await page.$$('.wy-inspector .wy-button');
        assert(palette.length > 1, 'the block palette offers something to add');
        const text = await buttonSaying(page, 'Text');
        if (!assert(text, 'a text block is in the palette')) {
            return summary('Authoring a blank page');
        }
        await text.click();
        await page.waitForSelector('.ProseMirror p', { timeout: 5000 }).catch(() => {});
        reportProblems(page, 'adding a block');
        await shot(page, 'block-added');

        // ---- type into it -------------------------------------------------
        const SENTENCE = 'Typed in a real browser.';
        const typed = await page.evaluate(() => {
            const paragraph = document.querySelector('.ProseMirror p');
            if (!paragraph) {
                return false;
            }
            const range = document.createRange();
            range.selectNodeContents(paragraph);
            range.collapse(false);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            return true;
        });
        if (assert(typed, 'the caret can be put in the block')) {
            await page.keyboard.type(SENTENCE);
            const onPage = await page.evaluate(() => document.querySelector('.ProseMirror').textContent);
            assert(onPage.includes(SENTENCE), 'what was typed appears on the page',
                'The editable has: ' + JSON.stringify(onPage.slice(0, 120)));
        }
        reportProblems(page, 'typing');

        // ---- save, and come back ------------------------------------------
        await (await buttonSaying(page, 'Save')).click();
        await page.waitForFunction(
            () => /Saved|Problem|problem/.test(document.querySelector('.wy-bar__status').textContent),
            { timeout: 15000 },
        ).catch(() => {});
        const saved = await statusText(page);
        assert(/Saved/.test(saved), 'it saved', 'The status bar says "' + saved + '"');
        reportProblems(page, 'saving');
        await shot(page, 'saved');

        await go(page, '/admin/pages/' + pageId + '/editor');
        const afterReload = await page.evaluate(
            () => (document.querySelector('.ProseMirror') || {}).textContent || '',
        );
        assert(afterReload.includes(SENTENCE), 'and it is still there after a reload',
            'The reloaded surface has: ' + JSON.stringify(afterReload.slice(0, 120))
            + '. The save reported success and the round trip lost it.');
        reportProblems(page, 'the reloaded surface');
        await shot(page, 'after-reload');
    } finally {
        if (pageId) {
            await removePage(page, pageId);
        }
        await browser.close();
    }

    return summary('A page that starts empty can be authored');
}

async function statusText(page) {
    return page.$eval('.wy-bar__status', (node) => node.textContent.trim()).catch(() => '');
}

/** The bar and the palette are buttons with words on them, which is how an author finds them. */
async function buttonSaying(page, label) {
    for (const button of await page.$$('.wy-button, button')) {
        const text = (await button.evaluate((node) => (node.textContent || '').trim()));
        if (text === label || text.startsWith(label)) {
            return button;
        }
    }
    return null;
}

/** Put the catalogue back. The form screen carries the token the delete needs. */
async function removePage(page, id) {
    await go(page, '/admin/pages/' + id);
    const token = await tokenOn(page);
    if (!token) {
        note('could not find a token to delete page ' + id + ' - it is still there');
        return;
    }
    const status = await page.evaluate(async (pageId, csrf) => {
        const body = new URLSearchParams();
        body.set('_token', csrf);
        const response = await fetch('/admin/pages/' + pageId + '/delete', {
            method: 'POST', body, redirect: 'follow',
        });
        return response.status;
    }, id, token);
    if (status < 400) {
        ok('the test article was deleted again (page ' + id + ')');
    } else {
        fail('could not delete the test article (page ' + id + '): ' + status);
    }
}

process.exit(await main());
