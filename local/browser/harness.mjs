//
// A BROWSER, AT LAST.
//
// Every check in local/bin/ stops at the served markup. They are good checks -
// they have caught a stylesheet that could reach page layout, four separate
// per-request nonce sources, and an editing surface drifting from the
// published page - but not one of them can see whether React mounted, whether
// a click did anything, or whether a thing is where it looks like it is. Every
// visual fault in this project so far was caught by the user, by eye, after
// the fact. See docs/browser-testing.md.
//
// This is the shared half: launching, watching for the things a browser can
// see and a curl cannot, signing in, and the OK/FAIL reporting the other
// scripts in local/bin/ use, so a journey reads the same as a shell check.
//
// ---------------------------------------------------------------------------
// WHAT COUNTS AS A FAILURE
// ---------------------------------------------------------------------------
//
// An assertion that fails, obviously. But also, and this is the point of using
// a browser at all:
//
//   * anything thrown on the page - `pageerror` - because a 200 with a broken
//     bundle looks exactly like a 200 with a working one from the server side;
//   * `console.error`, for the same reason: React reports a crashed render
//     there and nowhere else;
//   * any subresource that does not load. ASSETS HERE ARE REVVED-ONLY, so a
//     stale rev-manifest.json makes every stylesheet 404 while every page
//     still returns 200 - a design catastrophe that no server-side check can
//     see. The harness says that in those words rather than listing URLs.
//
// A failed image is reported but is NOT a failure by itself: the seed ships
// programmes with no picture, and that is a legitimate state of the catalogue
// rather than a fault in the page.
//
import puppeteer from 'puppeteer';
import { mkdirSync, rmSync } from 'fs';
import { dirname, join } from 'path';
import { fileURLToPath } from 'url';

const HERE = dirname(fileURLToPath(import.meta.url));

export const BASE = process.env.BASE || 'http://localhost:8000';
export const USERNAME = process.env.USER_NAME || 'admin';
export const PASSWORD = process.env.PASS || 'admin-wave-secret-1';

// Gitignored, and emptied at the start of each run so what is in it is always
// this run's: a stale screenshot that happens to look right is worse than none.
export const SHOTS = process.env.SHOTS || join(HERE, 'screenshots');

export const DESKTOP = { width: 1280, height: 900 };
// A phone, where nobody has ever looked. 390x844 is an iPhone 12-15 viewport.
export const PHONE = { width: 390, height: 844, isMobile: true, hasTouch: true };

let failures = 0;
let checks = 0;
const shotsTaken = [];

export function ok(message) {
    checks++;
    console.log('OK    ' + message);
}

export function fail(message, detail) {
    checks++;
    failures++;
    console.log('FAIL  ' + message);
    if (detail) {
        String(detail).split('\n').forEach((line) => console.log('      ' + line));
    }
}

export function note(message) {
    console.log('      ' + message);
}

export function assert(condition, message, detail) {
    if (condition) {
        ok(message);
    } else {
        fail(message, detail);
    }
    return !!condition;
}

export function resetShots() {
    rmSync(SHOTS, { recursive: true, force: true });
    mkdirSync(SHOTS, { recursive: true });
}

/**
 * A page that watches itself.
 *
 * The arrays hang off the page object so a journey can read them at any point
 * - `page.problems.errors` after an interaction is how you tell a click that
 * threw from a click that did nothing.
 */
export async function openPage(browser, viewport = DESKTOP) {
    const page = await browser.newPage();
    await page.setViewport(viewport);

    const problems = { errors: [], assets: [], images: [] };
    page.problems = problems;

    page.on('pageerror', (error) => problems.errors.push(String(error)));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            const text = message.text();
            // A subresource that fails is reported by the network listener
            // below, with its URL; the console copy of it says only "Failed to
            // load resource", which would double every asset fault and explain
            // none of them.
            if (!/Failed to load resource/.test(text)) {
                problems.errors.push(text);
            }
        }
    });
    const record = (url, what) => {
        if (/favicon\.ico$/.test(url)) {
            return;
        }
        if (/\.(png|jpe?g|gif|webp|svg)(\?|$)/i.test(url) && !/\/assets\//.test(url)) {
            problems.images.push(url + ' — ' + what);
        } else {
            problems.assets.push(url + ' — ' + what);
        }
    };
    page.on('requestfailed', (request) => {
        record(request.url(), (request.failure() && request.failure().errorText) || 'failed');
    });
    page.on('response', (response) => {
        if (response.status() >= 400 && response.request().resourceType() !== 'document') {
            record(response.url(), String(response.status()));
        }
    });

    return page;
}

/** Everything the page has complained about since it was opened, then forget it. */
export function takeProblems(page) {
    const problems = page.problems;
    page.problems = { errors: [], assets: [], images: [] };
    return problems;
}

/**
 * Report what the page complained about while a step ran.
 *
 * Called at the end of each step rather than once at the end of a journey, so
 * that a thrown exception is attributed to the click that caused it.
 */
export function reportProblems(page, where) {
    const problems = takeProblems(page);

    problems.errors.forEach((error) => {
        fail('something threw on ' + where, error);
    });

    if (problems.assets.length) {
        fail(problems.assets.length + ' asset(s) did not load on ' + where);
        note('Assets here are REVVED-ONLY: public/assets holds hashed filenames and');
        note('the templates read rev-manifest.json. A stale manifest makes every');
        note('stylesheet 404 while every page still returns 200, which in a browser');
        note('looks like a design catastrophe and is a build problem. Run');
        note('`yarn run gulp-ci` before reading anything into the screenshots.');
        problems.assets.slice(0, 6).forEach((asset) => note('  ' + asset));
    }

    if (problems.images.length) {
        note(problems.images.length + ' image(s) did not load on ' + where
            + ' (not a failure: the catalogue may legitimately have none)');
        problems.images.slice(0, 4).forEach((image) => note('  ' + image));
    }

    return problems;
}

/** A full-page screenshot, named so a human can flick through them in order. */
export async function shot(page, name) {
    const file = join(SHOTS, String(shotsTaken.length + 1).padStart(2, '0') + '-' + name + '.png');
    await page.screenshot({ path: file, fullPage: true });
    shotsTaken.push(file);
    return file;
}

export async function go(page, path, options = {}) {
    const response = await page.goto(BASE + path, {
        waitUntil: options.waitUntil || 'networkidle2',
        timeout: options.timeout || 30000,
    });
    return response;
}

/**
 * Sign in to Admin.
 *
 * The form carries its own CSRF token and the authenticator is hand-written
 * (there is no SecurityBundle in this installation), so this does what a
 * person does: open the form, type, submit. If the credentials are wrong the
 * page comes back as the login form again, which is what the assertion looks
 * for - a 200 is not evidence of anything here.
 */
export async function signIn(page) {
    await go(page, '/admin/login');
    await page.type('input[name="username"]', USERNAME);
    await page.type('input[name="password"]', PASSWORD);
    await submitFormOf(page, 'input[name="password"]');
    const signedIn = !(await page.$('input[name="password"]'));
    assert(signedIn, 'signed in to Admin as ' + USERNAME,
        'The login form came back. Set USER_NAME= and PASS= if they are not the defaults.');
    return signedIn;
}

/** The hidden CSRF token on whatever page is open, for the forms that need one. */
export async function tokenOn(page) {
    return page.$eval('input[name="_token"]', (input) => input.value).catch(() => null);
}

/**
 * Click the thing whose text says what it does.
 *
 * Journeys are written in the user's terms - "click Add a row" - and not in
 * selectors, because a selector that silently matches nothing is how a browser
 * test ends up asserting that a page it never reached is fine.
 */
export async function clickText(page, selector, text, options = {}) {
    const elements = await page.$$(selector);
    for (const element of elements) {
        const label = (await element.evaluate((node) => (node.textContent || '').trim())) || '';
        if (options.exact ? label === text : label.includes(text)) {
            if (options.navigates) {
                await Promise.all([
                    page.waitForNavigation({ waitUntil: 'networkidle2' }),
                    element.click(),
                ]);
            } else {
                await element.click();
            }
            return true;
        }
    }
    return false;
}

/**
 * Submit the form that a given field belongs to.
 *
 * NOT `page.click('button[type="submit"]')`, which is the obvious thing and is
 * wrong on every Admin screen: the masthead carries a SIGN OUT form, so the
 * first submit button in the document signs you out and the journey then
 * reports that the page it was trying to use has become the login screen.
 * Found the hard way, in the first five minutes of using this harness.
 */
export async function submitFormOf(page, fieldSelector) {
    const field = await page.$(fieldSelector);
    if (!field) {
        return false;
    }
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle2' }),
        field.evaluate((node) => {
            const form = node.form;
            const button = form.querySelector('button[type="submit"], input[type="submit"]');
            if (button) {
                button.click();
            } else {
                form.submit();
            }
        }),
    ]);
    return true;
}

/**
 * Tidy up after a run that did not finish.
 *
 * Each journey deletes what it made, in a `finally` - but a journey killed by
 * a timeout never reaches it, and the next run then finds its own fixtures
 * already there, pickers full of debris, and counts that do not add up. This
 * removes anything left behind whose title starts with the journey's prefix,
 * through the same admin delete a person would use, and says what it took.
 *
 * It only ever matches titles the journeys themselves write. Nothing else in
 * a catalogue is called "Browser check — …".
 */
export async function removeLeftovers(page, prefix = 'Browser check') {
    const found = [];
    // The shell checks make fixtures too - local/bin/wysiwyg-blank-page.sh
    // calls its pages "Blank page check (article)" - and they are left behind
    // by exactly the same kind of interruption. One sweep, both names.
    const prefixes = [prefix, 'Blank page check'];

    await go(page, '/admin/programmes?q=' + encodeURIComponent(prefix));
    const programmes = await page.$$eval('a[href^="/admin/programmes/"]', (anchors, starts) => anchors
        .filter((anchor) => starts.some((start) => (anchor.textContent || '').trim().startsWith(start)))
        .map((anchor) => (anchor.getAttribute('href').match(/\/admin\/programmes\/(\d+)/) || [])[1])
        .filter(Boolean), prefixes).catch(() => []);

    // Deepest first: a parent with children refuses to go, correctly.
    for (const id of [...new Set(programmes)].reverse()) {
        await go(page, '/admin/programmes/' + id + '/settings');
        const token = await tokenOn(page);
        if (!token) {
            continue;
        }
        const status = await page.evaluate(async (programmeId, csrf) => {
            const body = new URLSearchParams();
            body.set('_token', csrf);
            return (await fetch('/admin/programmes/' + programmeId + '/delete', { method: 'POST', body })).status;
        }, id, token);
        if (status < 400) {
            found.push('programme ' + id);
        }
    }

    await go(page, '/admin/pages');
    const pages = await page.$$eval('a[href^="/admin/pages/"]', (anchors, starts) => anchors
        .filter((anchor) => starts.some((start) => (anchor.textContent || '').trim().startsWith(start)))
        .map((anchor) => (anchor.getAttribute('href').match(/\/admin\/pages\/(\d+)/) || [])[1])
        .filter(Boolean), prefixes).catch(() => []);

    for (const id of [...new Set(pages)]) {
        await go(page, '/admin/pages/' + id);
        const token = await tokenOn(page);
        if (!token) {
            continue;
        }
        const status = await page.evaluate(async (pageId, csrf) => {
            const body = new URLSearchParams();
            body.set('_token', csrf);
            return (await fetch('/admin/pages/' + pageId + '/delete', { method: 'POST', body })).status;
        }, id, token);
        if (status < 400) {
            found.push('page ' + id);
        }
    }

    if (found.length) {
        note('tidied up after an earlier run: ' + found.join(', '));
    }
    return found.length;
}

export async function launch() {
    return puppeteer.launch({
        headless: true,
        // Deterministic rendering for screenshots that are compared by eye
        // between runs: no device pixel ratio surprises, no scrollbar width
        // differences between a headless shell and a real window.
        args: ['--font-render-hinting=none', '--hide-scrollbars'],
    });
}

export function summary(title) {
    console.log('');
    if (failures > 0) {
        console.log(failures + ' problem(s) out of ' + checks + ' checks. ' + title + ' is not right yet.');
    } else {
        console.log('All ' + checks + ' checks passed. ' + title + '.');
    }
    if (shotsTaken.length) {
        console.log('');
        console.log(shotsTaken.length + ' screenshot(s) in ' + SHOTS);
    }
    return failures;
}

export function failureCount() {
    return failures;
}
