//
// WALK EVERY ADMIN SCREEN, THEN DO SOMETHING ON ONE.
//
// Two halves, because "does the admin work" is two questions.
//
// THE SWEEP crawls Admin from the dashboard, following every link it finds
// under /admin, and requires each page to be a 200 that throws nothing. It is
// a crawl rather than a list of routes because a list goes stale the week
// after it is written, and because a link that exists and leads to a 500 is
// itself the bug - a route table would never have noticed that the drill-down
// linked somewhere nothing answers.
//
// It will not follow anything that changes the world: `/delete`, `/logout`,
// `/state` and the API are skipped by shape, and only GET is followed. The
// only mutations here are the ones the second half makes deliberately.
//
// THE ACTIONS then do the things an admin actually does - make a programme,
// see it in the drill-down, open its page, change it, delete it - and check
// each step by what the next screen says, not by the status code.
//
import {
    DESKTOP, assert, fail, go, launch, note, ok, openPage, removeLeftovers, reportProblems, resetShots, shot, signIn, submitFormOf, summary, tokenOn,
} from './harness.mjs';

const LIMIT = Number(process.env.LIMIT || 60);

// Shapes that act rather than show. `/admin/logout` would end the session
// halfway through the crawl, which is a failure that looks like forty.
const NEVER = /\/(delete|logout|rebuild|state|published)(\/|$|\?)|\/admin\/api\//;

// The crawl is BREADTH, not depth: a demo catalogue has 120 broadcasts and
// their detail pages are one template, so visiting all of them would spend the
// whole budget proving the same thing 120 times and never reach the services
// screens. Two of each shape is enough to find a template that throws.
const PER_SHAPE = Number(process.env.PER_SHAPE || 2);

// One screenshot per section, not per page: forty pictures of list screens is
// not something anybody looks through.
const PHOTOGRAPH = [
    '/admin', '/admin/programmes', '/admin/pages', '/admin/podcast',
    '/admin/services', '/admin/images', '/admin/promotions', '/admin/broadcasts',
    '/admin/contributors', '/admin/maintenance',
];

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);

    try {
        if (!await signIn(page)) {
            return summary('Admin');
        }
        await removeLeftovers(page);

        const visited = await sweep(page);
        console.log('');
        ok('crawled ' + visited.size + ' Admin screens from the dashboard');

        console.log('');
        console.log('And now doing something, rather than looking at it.');
        console.log('');
        await actions(page);
    } finally {
        await browser.close();
    }

    return summary('Admin');
}

/** Breadth-first from the dashboard, following only what shows rather than acts. */
async function sweep(page) {
    const queue = ['/admin'];
    const visited = new Set();
    const shapes = new Map();

    // "/admin/broadcasts/119?x=1" and "/admin/broadcasts/55" are one shape.
    const shapeOf = (path) => path.split('?')[0].replace(/\/\d+(?=\/|$)/g, '/{id}')
        + (path.includes('?') ? '?' + path.split('?')[1].replace(/=[^&]*/g, '=') : '');

    while (queue.length && visited.size < LIMIT) {
        const path = queue.shift();
        if (visited.has(path)) {
            continue;
        }
        const shape = shapeOf(path);
        const seenOfShape = shapes.get(shape) || 0;
        if (seenOfShape >= PER_SHAPE) {
            continue;
        }
        shapes.set(shape, seenOfShape + 1);
        visited.add(path);

        const response = await go(page, path);
        const status = response ? response.status() : 0;
        if (status !== 200) {
            fail(path + ' returned ' + status);
            continue;
        }
        const problems = reportProblems(page, path);
        if (!problems.errors.length) {
            ok(path + '  —  ' + (await page.title()).replace(' - Admin - OpenProgrammes', ''));
        }

        if (PHOTOGRAPH.includes(path)) {
            await shot(page, 'admin' + path.replace(/\//g, '-'));
        }

        for (const href of await page.$$eval('a[href^="/admin"]', (as) => as.map((a) => a.getAttribute('href')))) {
            const next = href.split('#')[0];
            if (!next || NEVER.test(next) || visited.has(next) || queue.includes(next)) {
                continue;
            }
            queue.push(next);
        }
    }

    if (queue.length) {
        note('stopped at ' + LIMIT + ' screens with ' + queue.length + ' still queued (LIMIT= to raise it)');
    }
    note('covering ' + shapes.size + ' distinct kinds of screen');
    return visited;
}

/** Make a programme, find it, open it, change it, delete it. */
async function actions(page) {
    const TITLE = 'Browser check — a brand';
    const RENAMED = 'Browser check — renamed';
    let id = null;

    // ---- make one ---------------------------------------------------------
    await go(page, '/admin/programmes/new');
    await page.type('input[name="title"]', TITLE);
    await submitFormOf(page, 'input[name="title"]');

    // Creating a programme lands on its PAGE, which is /admin/edit/programmes/
    // <pid> - the editing surface - and not on a form. The numeric id this
    // journey needs afterwards is on the bar, as the "All settings" link.
    const landed = page.url();
    const settingsHref = await page.$$eval('a[href*="/settings"]',
        (as) => (as[0] ? as[0].getAttribute('href') : null)).catch(() => null);
    const match = (settingsHref || '').match(/\/admin\/programmes\/(\d+)/);
    id = match ? match[1] : null;
    if (!assert(id, 'made a brand through /admin/programmes/new, and it opened its page',
        'Landed on ' + landed + ' and found no settings link to say which programme that is.')) {
        return;
    }

    // ---- which opens its page, not a form ---------------------------------
    assert(await page.$('.wy-bar') !== null,
        '/admin/programmes/' + id + ' opens the programme\'s own page, with the editor on it',
        'No .wy-bar. /admin/programmes/{id} is supposed to BE the WYSIWYG; '
        + 'App\\Admin\\Wysiwyg\\SurfaceRegistry decides, and a brand is in it.');
    reportProblems(page, 'the new programme\'s page');
    await shot(page, 'new-brand-editor');

    // ---- find it again, the way an admin would ----------------------------
    await go(page, '/admin/programmes');
    const listed = await page.evaluate((title) => document.body.textContent.includes(title), TITLE);
    assert(listed, 'it is listed on /admin/programmes without searching for it',
        'A brand with no parent is a root, and the drill-down opens on the roots.');

    // A DRILL LINK ONLY EXISTS WHERE THERE IS SOMETHING INSIDE. The list
    // offers "N inside" on a container with children and says "Empty"
    // otherwise, which is why this is not required on a catalogue that has
    // just been created - the brand this journey made has nothing in it yet,
    // and an installation an hour old has nothing at all.
    const drill = await page.$$eval('a[href*="inside="]', (as) => as.map((a) => a.getAttribute('href')));
    if (!drill.length) {
        note('nothing in this catalogue has anything inside it, so there is no drill-down to '
            + 'follow: skipped');
    }
    if (drill.length) {
        await go(page, drill[0]);
        const breadcrumb = await page.$('.ad-breadcrumb, nav[aria-label="Breadcrumb"], .ad-crumbs');
        assert(await page.url().includes('inside='), 'drilling in keeps you in the list');
        assert(breadcrumb !== null || await page.evaluate(() => document.body.textContent.includes('All programmes')),
            'and says where you are, so you can come back out');
        reportProblems(page, 'the drill-down');
    }

    // ---- change it --------------------------------------------------------
    await go(page, '/admin/programmes/' + id + '/settings');
    await page.$eval('input[name="title"]', (input) => { input.value = ''; });
    await page.type('input[name="title"]', RENAMED);
    await submitFormOf(page, 'input[name="title"]');
    const renamed = await page.evaluate((title) => document.body.textContent.includes(title), RENAMED);
    assert(renamed, 'the settings form saved a new title and the page shows it',
        'After submitting, the page does not contain "' + RENAMED + '".');
    reportProblems(page, 'the settings form');

    // ---- and remove it ----------------------------------------------------
    await go(page, '/admin/programmes/' + id + '/settings');
    const token = await tokenOn(page);
    const status = await page.evaluate(async (programmeId, csrf) => {
        const body = new URLSearchParams();
        body.set('_token', csrf);
        const response = await fetch('/admin/programmes/' + programmeId + '/delete', { method: 'POST', body });
        return response.status;
    }, id, token);
    assert(status < 400, 'the test brand was deleted again (programme ' + id + ')',
        'The delete answered ' + status + ', so it is still in the catalogue.');

    // Asking for it again does not 404: Admin bounces an unknown programme
    // back to the list rather than showing a dead end, which is the right
    // answer for a thing somebody has just deleted and then gone Back to.
    // What matters is that it does not come back.
    await go(page, '/admin/programmes/' + id);
    const bounced = page.url().endsWith('/admin/programmes');
    assert(bounced, 'and asking for it afterwards lands back on the list',
        'It ended on ' + page.url() + '.');
    const stillListed = await page.evaluate((title) => document.body.textContent.includes(title), RENAMED);
    assert(!stillListed, 'and it is not in the list any more');
}

process.exit(await main());
