//
// HOW MANY STEPS DOES EACH ADMIN FLOW TAKE?
//
// The other journeys ask whether something works. This one asks what it
// COSTS, because "it works" and "it is usable" are different questions and
// only the first one has ever been checked here.
//
// A STEP is one thing a person does: a click, filling one field, or choosing
// one option. Loading a page is not a step; neither is reading. The count is
// taken by the journey doing the flow for real and counting its own actions,
// so it cannot drift from what the screens actually ask for - if a field is
// added to a form, the flow that fills it costs one more and this says so.
//
// Each flow has a BUDGET, which is a judgement, written down so it can be
// argued with. Over budget is a failure. The budgets are deliberately tight
// on the two flows this product exists for - publishing a podcast episode,
// and writing a page - and looser on the ones an author does rarely.
//
import {
    DESKTOP, assert, go, launch, note, ok, openPage, removeLeftovers,
    reportProblems, resetShots, shot, signIn, summary, tokenOn,
} from './harness.mjs';

const made = { programmes: [], pages: [] };
let steps = 0;
const start = () => { steps = 0; };
const step = () => { steps += 1; };

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);

    try {
        if (!await signIn(page)) {
            return summary('Admin flows');
        }
        await removeLeftovers(page);

        console.log('A step is one thing a person does: a click, a field, a choice.');
        console.log('');

        await publishAPodcastEpisode(page);
        await addAnEpisodeToAShow(page);
        await startAShow(page);
        await writeAPage(page);
        await featureSomething(page);
    } finally {
        await cleanUp(page);
        await browser.close();
    }

    return summary('Every admin flow is within its budget');
}

/** Click a button by its words, and count it. */
async function click(page, label) {
    const hit = await page.evaluate((wanted) => {
        const buttons = [...document.querySelectorAll('.wy-button, button, a.ad-button')]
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
        step();
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(resolve))).catch(() => {});
    }
    return hit;
}

/** Follow a link the author would click, and count it. */
async function follow(page, selector) {
    const href = await page.$eval(selector, (anchor) => anchor.getAttribute('href')).catch(() => null);
    if (!href) {
        return false;
    }
    step();
    await go(page, href);
    return true;
}

async function fill(page, selector, value) {
    const field = await page.$(selector);
    if (!field) {
        return false;
    }
    await field.click();
    await field.evaluate((node) => { node.value = ''; });
    await page.keyboard.type(value);
    step();
    return true;
}

async function choose(page, selector, matcher) {
    const chosen = await page.evaluate((target, pattern) => {
        const select = document.querySelector(target);
        if (!select) {
            return null;
        }
        const option = [...select.options].find((candidate) => candidate.value
            && new RegExp(pattern).test(candidate.textContent));
        if (!option) {
            return null;
        }
        select.value = option.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        const hidden = document.querySelector('input[name="' + (select.name || '') + '"]');
        if (hidden) {
            hidden.value = option.value;
        }
        return option.value;
    }, selector, matcher).catch(() => null);
    if (chosen !== null) {
        step();
    }
    return chosen;
}

async function submit(page, fieldSelector) {
    step();
    const field = await page.$(fieldSelector);
    if (!field) {
        return false;
    }
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}),
        field.evaluate((node) => {
            const button = node.form.querySelector('button[type="submit"], input[type="submit"]');
            if (button) {
                button.click();
            } else {
                node.form.submit();
            }
        }),
    ]);
    return true;
}

function report(name, budget, note_) {
    const within = steps <= budget;
    assert(within, name + ': ' + steps + ' steps (budget ' + budget + ')',
        'It costs ' + steps + '. ' + (note_ || ''));
    if (within && note_) {
        note(note_);
    }
}

// ---------------------------------------------------------------------------

async function publishAPodcastEpisode(page) {
    await go(page, '/admin');
    start();
    await click(page, 'Add a podcast episode');
    await go(page, '/admin/podcast');
    await choose(page, 'select', 'episode|podcast');
    await fill(page, 'input[name="title"]', 'Browser check — flow episode');
    const file = await page.$('input[name="file"]');
    if (file) {
        await file.uploadFile('seeds/media/sample-audio-tone.mp3');
        step();
    }
    await fill(page, 'textarea[name="description"]', 'Counted.');
    await submit(page, 'input[name="title"]');
    const match = page.url().match(/\/admin\/podcast\/(\d+)\/published/);
    if (match) {
        made.programmes.push(match[1]);
    }
    report('publish a podcast episode', 6,
        'The whole product for a podcaster: the button, which show, a title, the file, '
        + 'a description, publish.');
    reportProblems(page, 'publishing an episode');
    await shot(page, 'flow-podcast');
}

async function addAnEpisodeToAShow(page) {
    // From the show's own page, which is where an author is standing.
    await go(page, '/admin/programmes');
    const brand = await page.$$eval('a[href^="/admin/programmes/"]',
        (anchors) => (anchors.find((anchor) => /\/admin\/programmes\/\d+$/.test(anchor.getAttribute('href')))
            || {}).href || null).catch(() => null);
    if (!brand) {
        note('skipped: no programme to add an episode to');
        return;
    }
    await go(page, new URL(brand).pathname);
    start();
    if (!await click(page, 'Add an episode')) {
        note('skipped: this programme does not take episodes');
        return;
    }
    await fill(page, '.wy-inspector input[type="text"]', 'Browser check — flow child');
    await click(page, 'Add it');
    await page.waitForNetworkIdle({ idleTime: 300, timeout: 5000 }).catch(() => {});
    report('add an episode to a show, from its page', 3,
        'Standing on the programme, so nobody has to say which one it belongs to.');
    reportProblems(page, 'adding an episode');
}

async function startAShow(page) {
    await go(page, '/admin');
    start();
    await click(page, 'New brand');
    await go(page, '/admin/programmes/new');
    await fill(page, 'input[name="title"]', 'Browser check — flow brand');
    await submit(page, 'input[name="title"]');
    const href = await page.$$eval('a[href*="/settings"]',
        (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
    const id = ((href || '').match(/\/admin\/programmes\/(\d+)/) || [])[1];
    if (id) {
        made.programmes.push(id);
    }
    report('start a new show', 3, 'A title is the only thing asked for; everything else has a default.');
}

async function writeAPage(page) {
    await go(page, '/admin/pages');
    start();
    if (!await click(page, 'New article')) {
        // However the author gets there, getting there is a step. Counted
        // whichever way it happens, or the number moves when a button's
        // wording does and the budget becomes a measure of the harness.
        step();
        await go(page, '/admin/pages/new?type=article');
    }
    await fill(page, 'input[name="title"]', 'Browser check — flow page');
    await submit(page, 'input[name="title"]');
    // No step for "open the editor": creating a page lands on it.
    let id = ((page.url().match(/\/admin\/pages\/(\d+)/) || [])[1]);
    if (!id) {
        const settings = await page.$$eval('a[href^="/admin/pages/"]',
            (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
        id = ((settings || '').match(/\/admin\/pages\/(\d+)/) || [])[1];
    }
    if (id) {
        made.pages.push(id);
    }
    // NO "Add a row" STEP. An article with no rows yet gets one made for it
    // by `insertBlock()` - `target.needsRow` - so asking for a block on an
    // empty page is enough. The button is there for a SECOND row, which is a
    // layout decision rather than the first thing anybody does.
    await click(page, 'Add a block');
    await click(page, 'Text');
    await page.keyboard.type('Words on a page.');
    step();
    await click(page, 'Save');
    await page.waitForNetworkIdle({ idleTime: 300, timeout: 8000 }).catch(() => {});
    await click(page, 'Publish');
    await page.waitForNetworkIdle({ idleTime: 300, timeout: 8000 }).catch(() => {});
    report('write a page and publish it', 8,
        'New article, a title, create - which opens the page, rather than the settings '
        + 'form it used to - then a block, the words, save, publish. The row the block '
        + 'needs is made for it.');
    reportProblems(page, 'writing a page');
    await shot(page, 'flow-page');
}

async function featureSomething(page) {
    const id = made.programmes[made.programmes.length - 1];
    if (!id) {
        note('skipped: nothing to feature anything on');
        return;
    }
    await go(page, '/admin/programmes/' + id);
    start();
    if (!await click(page, 'Add a featured item')) {
        note('skipped: this page does not offer featured items');
        return;
    }
    const opened = await page.evaluate(() => {
        const field = [...document.querySelectorAll('.wy-picker, .wy-field')]
            .find((element) => (element.textContent || '').includes('Where it goes'));
        const button = field && [...field.querySelectorAll('button')]
            .find((candidate) => /Choose/.test(candidate.textContent || ''));
        if (!button) {
            return false;
        }
        button.click();
        return true;
    }).catch(() => false);
    if (opened) {
        step();
        const search = await page.$('.wy-picker__panel input[type="search"]');
        if (search) {
            await search.click();
            await page.keyboard.type('Programme');
            step();
            await page.waitForFunction(() => document.querySelectorAll('.wy-picker__choose').length > 0,
                { timeout: 8000 }).catch(() => {});
            const results = await page.$$('.wy-picker__choose');
            if (results.length) {
                await results[0].click();
                step();
            }
        }
    }
    await click(page, 'Add it');
    await page.waitForNetworkIdle({ idleTime: 300, timeout: 5000 }).catch(() => {});
    report('feature something on a programme page', 5,
        'Open the panel, open the picker, type, choose, add.');
    reportProblems(page, 'featuring something');
}

async function cleanUp(page) {
    for (const id of made.pages) {
        await go(page, '/admin/pages/' + id);
        const token = await tokenOn(page);
        if (token) {
            await page.evaluate(async (pageId, csrf) => {
                const body = new URLSearchParams();
                body.set('_token', csrf);
                await fetch('/admin/pages/' + pageId + '/delete', { method: 'POST', body });
            }, id, token);
        }
    }
    await removeLeftovers(page);
    ok('everything this journey made was deleted again');
}

process.exit(await main());
