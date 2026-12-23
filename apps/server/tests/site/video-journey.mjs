// The journey of a public health video (plan-WP-10 decision 42, journey 10): a visitor plays the test clip piece by piece,
// in the installed Google Chrome, because the Chromium that Playwright brings has no H.264 and no AAC.
// site-journeys.mjs calls videoJourney(); the served database needs `php tests/site/test-clip.php` after sample:seed.
// Alone, against a served app (without the menu, FROM_LIST=1):
//   SITE_ORIGIN=http://127.0.0.1:58010 node tests/site/video-journey.mjs
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';

const CLIP = 'নমুনা: পরীক্ষার ভিডিও, ঘড়ি চলে';
const MENU = 'মেনু খুলুন';
const PLAY = 'চালান';
const PIECE = 1024 * 1024;

/** A visitor of their own: the page, every answer of the play route, the two addresses given, every host asked. */
async function visitor(browser, site, { width, height, lowData = false }) {
    const context = await browser.newContext({
        viewport: { width, height },
        screen: { width, height },
    });
    context.setDefaultTimeout(30_000);
    if (lowData) {
        await context.addCookies([
            { name: 'dorodi_low_data', value: '1', url: site.origin },
        ]);
    }

    const page = await context.newPage();
    const seen = {
        page,
        context,
        asked: [],
        pieces: [],
        play: null,
        hosts: new Set(),
    };
    context.on('request', (request) => {
        const url = new URL(request.url());
        if (url.host) {
            seen.hosts.add(url.host);
        }
        if (url.pathname.startsWith('/media/videos/')) {
            seen.asked.push(url.pathname);
        }
    });
    page.on('response', async (response) => {
        const { pathname } = new URL(response.url());
        if (pathname.startsWith('/media/videos/')) {
            const { 'content-range': range = '' } = response.headers();
            const [, first, last, size] =
                /^bytes (\d+)-(\d+)\/(\d+)$/.exec(range) ?? [];
            seen.pieces.push({
                status: response.status(),
                first: Number(first),
                last: Number(last),
                size: Number(size),
            });
        } else if (
            response.request().headers()['x-inertia-partial-data'] === 'play'
        ) {
            seen.play = (await response.json()).props.play;
        }
    });

    return seen;
}

/** From the home page through the menu to the clip, as a visitor goes. */
async function openClip({ page, asked }, site, fromMenu) {
    await page.goto(`${site.origin}${fromMenu ? '/bn' : '/bn/videos'}`);
    if (fromMenu) {
        // Last in rank, so it stands in the menu behind the button at every width (lead decision K1).
        await page.getByRole('button', { name: MENU }).click();
        await page.locator('[role="dialog"] a[href="/bn/videos"]').click();
        await page.waitForURL('**/bn/videos');
    }
    await page.getByRole('link', { name: CLIP }).click();
    await page.waitForURL(/\/bn\/videos\/[0-9a-f-]{36}$/);
    await page.getByRole('button', { name: PLAY }).waitFor();
    // Time enough for a page that fetches too early to give itself away.
    await page.waitForTimeout(1_000);
    assert.deepEqual(
        asked,
        [],
        'pieces of the film asked for before the press',
    );
}

const film = (page, read) => page.locator('main video').evaluate(read);

async function runs(page, past, what) {
    await page
        .waitForFunction(
            (second) => {
                const video = document.querySelector('main video');

                return (
                    video &&
                    !video.paused &&
                    !video.seeking &&
                    video.currentTime > second
                );
            },
            past,
            { timeout: 45_000 },
        )
        .catch(() => {
            throw new Error(`${what}: the film did not pass second ${past}`);
        });
}

async function onAWideScreen(browser, site, fromMenu) {
    const seen = await visitor(browser, site, { width: 1440, height: 900 });
    const { page, pieces } = seen;
    await openClip(seen, site, fromMenu);
    await page.getByRole('button', { name: PLAY }).click();
    await runs(page, 1, 'after the press');

    const { first, last, size } =
        pieces.find((piece) => piece.first === 0) ?? {};
    assert.equal(first, 0, 'the first piece starts at byte 0');
    const duration = await film(page, (video) => video.duration);
    const endOfFirst = ((last + 1) / size) * duration;
    assert.ok(
        endOfFirst < duration / 2,
        'the clip is long enough to need many pieces',
    );

    // Four times as fast: the check is that the film goes on, not that somebody waits for it.
    await film(page, (video) => void (video.playbackRate = 4));
    // The clock in the picture: the time of a frame that was really drawn, not of the control bar.
    const drawn = await page.locator('main video').evaluate(
        (video, past) =>
            new Promise((resolve, reject) => {
                const late = setTimeout(
                    () =>
                        reject(
                            new Error(`no picture drawn after second ${past}`),
                        ),
                    60_000,
                );
                const look = (_now, { mediaTime }) => {
                    if (mediaTime > past) {
                        clearTimeout(late);
                        resolve(mediaTime);
                    } else {
                        video.requestVideoFrameCallback(look);
                    }
                };
                video.requestVideoFrameCallback(look);
            }),
        endOfFirst + 1,
    );
    assert.ok(
        drawn > endOfFirst,
        'the picture passes the end of the first piece',
    );

    const jump = Math.floor(duration * 0.85);
    await film(page, (video) => void (video.playbackRate = 1));
    await page
        .locator('main video')
        .evaluate((video, second) => void (video.currentTime = second), jump);
    await runs(page, jump + 1, 'after a jump forward');
    await page
        .locator('main video')
        .evaluate((video) => void (video.currentTime = 2));
    await runs(page, 3, 'after a jump back');

    assert.ok(pieces.length >= 3, `only ${pieces.length} pieces were fetched`);
    for (const piece of pieces) {
        assert.equal(piece.status, 206, 'the status of a piece');
        assert.ok(piece.last - piece.first < PIECE, 'a piece above 1 MB');
    }
    assert.deepEqual(
        [...new Set(seen.asked)],
        [new URL(seen.play.standard, site.origin).pathname],
        'the file a wide screen plays',
    );

    return seen;
}

/** The low-data file and no other. */
async function savesData(browser, site, screen, fromMenu) {
    const name = `${screen.width} x ${screen.height}${screen.lowData ? ', low data' : ''}`;
    const seen = await visitor(browser, site, screen);
    // The top menu of a phone is behind a button: the menu itself is proven by the other journeys.
    await openClip(seen, site, fromMenu && screen.width >= 1024);
    await seen.page.getByRole('button', { name: PLAY }).click();
    await runs(seen.page, 1, name);
    assert.deepEqual(
        [...new Set(seen.asked)],
        [new URL(seen.play.lowData, site.origin).pathname],
        `${name}: the file that is asked for`,
    );

    return seen;
}

export async function videoJourney(site, { fromMenu = true } = {}) {
    // A missing Chrome is a failure, never a skip.
    const browser = await chromium.launch({ channel: 'chrome' });

    try {
        const visitors = [
            await onAWideScreen(browser, site, fromMenu),
            await savesData(
                browser,
                site,
                { width: 390, height: 844 },
                fromMenu,
            ),
            await savesData(
                browser,
                site,
                { width: 844, height: 390 },
                fromMenu,
            ),
            await savesData(
                browser,
                site,
                { width: 1440, height: 900, lowData: true },
                fromMenu,
            ),
        ];
        assert.deepEqual(
            [...new Set(visitors.flatMap(({ hosts }) => [...hosts]))],
            [site.host],
            'every host the pages asked',
        );

        return { pieces: visitors.map(({ pieces }) => pieces.length) };
    } finally {
        await browser.close();
    }
}

if (
    process.argv[1] &&
    import.meta.url === pathToFileURL(process.argv[1]).href
) {
    if (!process.env.SITE_ORIGIN) {
        console.error('SITE_ORIGIN is not set.');
        process.exit(1);
    }
    const { pieces } = await videoJourney(new URL(process.env.SITE_ORIGIN), {
        fromMenu: process.env.FROM_LIST !== '1',
    });
    console.log(
        `ok  a health video plays piece by piece (pieces: ${pieces.join(', ')})`,
    );
}
