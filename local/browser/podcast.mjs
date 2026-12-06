//
// PUBLISH A PODCAST EPISODE, THE WAY THE PERSON THIS IS FOR WOULD.
//
// Journey 1 of docs/browser-testing.md, and the headline one: this product is
// meant to be usable by somebody whose whole catalogue is a podcast, and the
// claim on the dashboard is that it takes one button and one form. Everything
// after the form - the episode page, the downloads page, the feed - has only
// ever been checked with curl, which cannot tell you whether the player on the
// page actually has audio in it.
//
// It uploads a real file (seeds/media/sample-audio-tone.mp3), follows every
// link the confirmation screen offers, and then takes the episode away again.
//
import {
    BASE, DESKTOP, assert, fail, go, launch, note, ok, openPage,
    removeLeftovers, reportProblems, resetShots, shot, signIn, submitFormOf, summary, tokenOn,
} from './harness.mjs';

const TITLE = 'Browser check — episode';
const FILE = process.env.AUDIO || 'seeds/media/sample-audio-tone.mp3';

async function main() {
    resetShots();
    const browser = await launch();
    const page = await openPage(browser, DESKTOP);
    let programmeId = null;
    // The show, when this journey had to make one - which is what happens on
    // an empty catalogue. Deleting only the episode would leave a podcast
    // behind, and the next run would then be offered a choice of shows that
    // the run before invented.
    let madeShowId = null;

    try {
        if (!await signIn(page)) {
            return summary('Publishing a podcast episode');
        }
        await removeLeftovers(page);

        // ---- the one button ------------------------------------------------
        await go(page, '/admin');
        const button = await page.$$eval('a[href="/admin/podcast"]', (as) => as.length);
        assert(button > 0, 'the dashboard offers "Add a podcast episode" as its first action');

        // ---- the one form --------------------------------------------------
        await go(page, '/admin/podcast');

        // WHICH SHOW, ALWAYS ASKED. It used to be assumed when there was only
        // one, which is how an episode ended up in a demo brand nobody chose.
        // One dropdown, one click; the form will not submit without it.
        const chose = await page.evaluate(() => {
            const select = [...document.querySelectorAll('select')]
                .find((element) => [...element.options].some((option) => /podcast|episode/i.test(option.textContent)));
            if (!select) {
                return null;
            }
            const option = [...select.options].find((candidate) => candidate.value
                && candidate.value !== 'new');
            if (!option) {
                return null;
            }
            select.value = option.value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            const hidden = document.querySelector('input[name="show"]');
            if (hidden) {
                hidden.value = option.value;
            }
            return option.textContent.trim();
        });
        if (chose === null) {
            note('no show to choose from: this site has no podcast yet, so the form names a new one');
            madeShowId = 'pending';
        } else {
            ok('chose the podcast to publish into: ' + chose);
        }

        await page.type('input[name="title"]', TITLE);
        await page.type('textarea[name="description"]', 'Uploaded by the browser harness.');
        const file = await page.$('input[name="file"]');
        if (!assert(file, 'the form takes an audio file')) {
            return summary('Publishing a podcast episode');
        }
        await file.uploadFile(FILE);
        await submitFormOf(page, 'input[name="title"]');

        const match = page.url().match(/\/admin\/podcast\/(\d+)\/published/);
        programmeId = match ? match[1] : null;
        if (!assert(programmeId, 'one submit published it',
            'Landed on ' + page.url() + '. The confirmation screen is '
            + '/admin/podcast/{id}/published.')) {
            return summary('Publishing a podcast episode');
        }
        reportProblems(page, 'the confirmation screen');
        await shot(page, 'published');

        // Which show it went into, so a show this journey invented can be
        // taken away again. The confirmation screen links to it.
        if (madeShowId === 'pending') {
            const showHref = await page.$$eval('a[href*="/admin/programmes/"]',
                (anchors) => (anchors[0] ? anchors[0].getAttribute('href') : null)).catch(() => null);
            madeShowId = ((showHref || '').match(/\/admin\/programmes\/(\d+)/) || [])[1] || null;
        }

        // ---- what the confirmation promises ---------------------------------
        //
        // It makes four claims - its own page, the downloads page, the feed,
        // and that the player there is the audio just uploaded - and each one
        // is a link. Follow all of them.
        const links = await page.$$eval('a[href]', (anchors) => anchors.map((a) => ({
            text: (a.textContent || '').trim(),
            href: a.getAttribute('href'),
        })));
        const linkTo = (pattern) => (links.find((link) => pattern.test(link.href)) || {}).href || null;

        const feedUrl = linkTo(/\.rss$/);
        assert(feedUrl, 'the confirmation gives the feed address to submit to a directory');

        const episodeUrl = linkTo(/^\/programmes\/[a-z0-9]{8}$/);
        const downloadsUrl = linkTo(/\/episodes\/downloads$/);

        // ---- the episode's own page ----------------------------------------
        if (assert(episodeUrl, 'and a link to the episode\'s own page')) {
            const response = await go(page, episodeUrl);
            assert(response.status() === 200, episodeUrl + ' is a page');
            assert(await page.evaluate((title) => document.body.textContent.includes(title), TITLE),
                'the episode page is the episode');

            // THE PART ONLY A BROWSER CAN ANSWER: is there audio in the player.
            const audio = await page.evaluate(() => {
                const element = document.querySelector('audio');
                if (!element) {
                    return { present: false };
                }
                const source = element.currentSrc || element.src
                    || (element.querySelector('source') || {}).src || '';
                return { present: true, source };
            });
            if (assert(audio.present, 'there is an <audio> element on it',
                'The media is plain HTML audio over an uploaded file; no element means '
                + 'the version or the media row did not get made.')) {
                assert(audio.source, 'and it has a file to play', 'Its src is empty.');
                const playable = await page.evaluate(() => new Promise((resolve) => {
                    const element = document.querySelector('audio');
                    if (element.readyState >= 1) {
                        resolve({ ok: true, duration: element.duration });
                        return;
                    }
                    const done = (ok) => resolve({ ok, duration: element.duration });
                    element.addEventListener('loadedmetadata', () => done(true), { once: true });
                    element.addEventListener('error', () => done(false), { once: true });
                    element.load();
                    setTimeout(() => done(element.readyState >= 1), 8000);
                }));
                assert(playable.ok, 'and the browser can read its metadata, so it really plays',
                    'loadedmetadata never fired. The file serves, or it does not - check '
                    + 'the Range handling in the media controller.');
                if (playable.ok && playable.duration) {
                    note('the player reports ' + Math.round(playable.duration) + ' seconds of audio');
                }
            }
            reportProblems(page, 'the episode page');
            await shot(page, 'episode');
        }

        // ---- the downloads page, which is the show's page -------------------
        if (assert(downloadsUrl, 'and a link to every episode with a file')) {
            const response = await go(page, downloadsUrl);
            assert(response.status() === 200, downloadsUrl + ' is a page');
            assert(await page.evaluate((title) => document.body.textContent.includes(title), TITLE),
                'the new episode is on it');
            reportProblems(page, 'the downloads page');
            await shot(page, 'downloads');
        }

        // ---- the feed -------------------------------------------------------
        if (feedUrl) {
            const feed = await page.evaluate(async (url) => {
                const response = await fetch(url);
                return { status: response.status, type: response.headers.get('content-type'), body: await response.text() };
            }, feedUrl);
            assert(feed.status === 200, 'the feed is served (' + feedUrl + ')');
            assert(/xml/.test(feed.type || ''), 'as XML', 'Content-Type is ' + feed.type);
            assert(feed.body.includes(TITLE), 'with the new episode in it');
            const enclosure = feed.body.match(/<enclosure[^>]*url="([^"]+)"/);
            if (assert(enclosure, 'and an <enclosure> for a client to download')) {
                const audio = await page.evaluate(async (url) => {
                    const response = await fetch(url, { headers: { Range: 'bytes=0-99' } });
                    return { status: response.status, type: response.headers.get('content-type'),
                        range: response.headers.get('content-range') };
                }, enclosure[1]);
                assert(audio.status === 206 || audio.status === 200,
                    'whose file serves (' + audio.status + ', ' + audio.type + ')');
                assert(audio.status === 206 && audio.range,
                    'and serves a byte range, which is what a podcast client asks for',
                    'Answered ' + audio.status + ' with Content-Range: ' + audio.range
                    + '. A client that seeks will download the whole file instead.');
            }
        }
    } finally {
        if (programmeId) {
            await removeProgramme(page, programmeId);
        }
        // After the episode, never before: a show with a child refuses to go,
        // which is the catalogue protecting a tree and is correct.
        if (madeShowId && madeShowId !== 'pending') {
            await removeProgramme(page, madeShowId);
        }
        await browser.close();
    }

    return summary('A podcast episode can be published');
}

async function removeProgramme(page, id) {
    await go(page, '/admin/programmes/' + id + '/settings');
    const token = await tokenOn(page);
    if (!token) {
        note('could not find a token to delete programme ' + id + ' - it is still there');
        return;
    }
    const status = await page.evaluate(async (programmeId, csrf) => {
        const body = new URLSearchParams();
        body.set('_token', csrf);
        return (await fetch('/admin/programmes/' + programmeId + '/delete', { method: 'POST', body })).status;
    }, id, token);
    if (status < 400) {
        ok('the test episode was deleted again (programme ' + id + ')');
    } else {
        fail('could not delete the test episode (programme ' + id + '): ' + status);
    }
}

process.exit(await main());
