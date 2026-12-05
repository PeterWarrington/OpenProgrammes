//
// WALK THE PUBLIC SITE AND TAKE PICTURES.
//
// Journey 4 of docs/browser-testing.md, and the one that answers the question
// none of the other checks can: what does it look like?
//
// It DISCOVERS where to go rather than holding a list of pids, because the
// default seed has three channels and NO programmes while `--demo` has twelve
// of them, and a tour that hardcodes `--demo`'s pids fails on a fresh
// installation for a reason that has nothing to do with the site. So it starts
// at the front page, follows what is actually linked, and says "skipped -
// nothing of this kind in the catalogue" where there is nothing to look at.
// A skip is not a pass and is never counted as one.
//
import {
    BASE, DESKTOP, PHONE, assert, fail, go, launch, note, ok,
    openPage, reportProblems, resetShots, shot, summary,
} from './harness.mjs';

const seen = new Set();

/** Visit, assert it is a page, photograph it, and say what broke while we were there. */
async function visit(page, path, name, { phone = false } = {}) {
    const response = await go(page, path);
    const status = response ? response.status() : 0;
    const where = path + (phone ? ' (phone)' : '');

    if (status !== 200) {
        fail(where + ' returned ' + status);
        reportProblems(page, where);
        return null;
    }

    const title = await page.title();
    ok(where + '  —  ' + title);
    await shot(page, name);
    reportProblems(page, where);
    return page;
}

/** Hrefs on the open page that are worth following, in document order. */
async function linksMatching(page, pattern) {
    const hrefs = await page.$$eval('a[href]', (anchors) => anchors.map((a) => a.getAttribute('href')));
    return hrefs
        .filter((href) => href && pattern.test(href))
        .map((href) => (href.startsWith('http') ? href.replace(BASE, '') : href))
        .filter((href) => href.startsWith('/'));
}

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);

    console.log('Walking ' + BASE + ' at ' + DESKTOP.width + 'px.');
    console.log('');

    // ---- the front page -------------------------------------------------
    await visit(page, '/programmes', 'home');

    // The master-brand cards and whatever each one offers: a schedule if the
    // service has one, an A-Z if it does not. Both are worth seeing.
    const serviceLinks = await linksMatching(page, /^\/(schedules|programmes)\//);
    const azLinks = await linksMatching(page, /\/programmes\/a-z/);
    // (added to below from the schedule page, which links its own A-Z)

    // ---- a schedule ------------------------------------------------------
    const schedule = (await linksMatching(page, /^\/schedules\/[a-z0-9]+$/))[0];
    if (schedule) {
        await visit(page, schedule, 'schedule');
        // A schedule page links to its service's A-Z, which is the way in to
        // the programmes of a service that HAS a schedule - the front page
        // offers such a service its schedule and not its A-Z.
        for (const link of await linksMatching(page, /\/programmes\/a-z/)) {
            if (!azLinks.includes(link)) {
                azLinks.push(link);
            }
        }
    } else {
        note('skipped: no service on the front page offers a schedule');
    }

    // ---- an A-Z, and a programme found through it -------------------------
    //
    // EVERY A-Z, not the first one: a service with nothing on it has an A-Z
    // with nothing in it, and the first service listed is not necessarily the
    // one with the programmes. Photograph the first; keep looking for one that
    // actually leads somewhere.
    let programmePath = null;
    if (!azLinks.length) {
        note('skipped: no A-Z is linked from the front page');
    }
    for (const [index, az] of azLinks.entries()) {
        await go(page, az);
        const found = await linksMatching(page, /^\/programmes\/[a-z0-9]{8}$/);
        if (index === 0 || (found.length && !programmePath)) {
            await visit(page, az, 'a-z' + (index ? '-' + (index + 1) : ''));
        }
        if (found.length && !programmePath) {
            programmePath = found[0];
            break;
        }
    }

    if (!programmePath) {
        // A service's own page lists what is on it, which is the other way in.
        for (const link of serviceLinks) {
            if (seen.has(link)) continue;
            seen.add(link);
            await go(page, link);
            const found = await linksMatching(page, /^\/programmes\/[a-z0-9]{8}$/);
            if (found.length) {
                programmePath = found[0];
                break;
            }
        }
    }

    if (!programmePath) {
        note('skipped: the catalogue has no programmes, so there is no programme page,');
        note('no episode list and no podcast to look at. This is the DEFAULT seed.');
        note('Run `bin/console app:seed:catalogue --demo --force` for a full tour.');
    } else {
        // ---- a programme, and everything its navigation offers ------------
        await visit(page, programmePath, 'programme');

        const navPaths = await linksMatching(page, new RegExp('^' + programmePath + '/'));
        const interesting = navPaths.filter((path, index) => navPaths.indexOf(path) === index).slice(0, 5);
        for (const path of interesting) {
            const name = path.split('/').slice(2).join('-');
            await visit(page, path, 'programme-' + name);
        }

        // ---- a collection or a season, which this wave gave a page --------
        // Reached from a thing that is in one: the "Featured in..." box. If
        // nothing in this catalogue is in a group there is nothing to see.
        const groupLinks = await linksMatching(page, /^\/programmes\/[a-z0-9]{8}$/);
        let group = null;
        for (const link of groupLinks.slice(0, 12)) {
            if (link === programmePath) continue;
            const response = await go(page, link);
            if (response && response.status() === 200) {
                const isGroup = await page.$('[data-edit-region="members"], .group__members') !== null
                    || /In this (collection|season)/i.test(await page.content());
                if (isGroup) {
                    group = link;
                    break;
                }
            }
        }
        if (group) {
            await visit(page, group, 'group');
        } else {
            note('skipped: nothing linked from the programme page is a collection or a season');
        }
    }

    // ---- the same site in a hand ----------------------------------------
    console.log('');
    console.log('And again at ' + PHONE.width + 'px, where nobody has ever looked.');
    console.log('');
    const phone = await openPage(browser, PHONE);
    await visit(phone, '/programmes', 'phone-home', { phone: true });
    if (schedule) {
        await visit(phone, schedule, 'phone-schedule', { phone: true });
    }
    if (programmePath) {
        await visit(phone, programmePath, 'phone-programme', { phone: true });
    }

    // A horizontal scrollbar at phone width is the fault this project is most
    // likely to have: the GEL grid is negative-margin based, and one element
    // that does not sit in a container makes the whole page shift sideways.
    for (const [path, label] of [['/programmes', 'the front page']]) {
        await go(phone, path);
        const overflow = await phone.evaluate(() => ({
            scroll: document.documentElement.scrollWidth,
            client: document.documentElement.clientWidth,
        }));
        assert(overflow.scroll <= overflow.client + 1,
            label + ' does not scroll sideways on a phone',
            'scrollWidth ' + overflow.scroll + ' > clientWidth ' + overflow.client
            + '. Something is wider than the viewport.');
    }

    await browser.close();
    return summary('The public site renders, and there are pictures of it');
}

process.exit(await main());
