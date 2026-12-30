// The journeys through the pages of the public website (plan-WP-10 decision 42, journeys 1 to 9, and decision 7): the language and its cookie,
// the back button, one head, low data, large text, no cookie from the site, a doctor from the home page to the sign-in, and
// the time to a page that answers (NFR-03). site-journeys.mjs runs them; the served database needs `sample:seed`.
import assert from 'node:assert/strict';
import { appendFile } from 'node:fs/promises';
import { judgeReady, READY_WITHIN_MS, readyRule } from './ready-rule.mjs';

const MENU = 'মেনু খুলুন';
const LOW_DATA = 'কম ডেটা';
const LARGE_TEXT = 'বড় লেখা';

const LOADS = 5;

/** How long the scripts of a slow page wait in `notLoaded`: well under the eight seconds of css/app.css, for a busy PC. */
const SCRIPTS_LATE_MS = 5_000;

const heading = (page) => page.getByRole('heading', { level: 1 });

/** A click of the site itself: the menu, not the address bar. */
async function openFromMenu(page, href) {
    await page.getByRole('button', { name: MENU }).click();
    await page.locator(`[role="dialog"] nav a[href="${href}"]`).click();
    await page.waitForURL(`**${href}`);
    await heading(page).waitFor();
}

async function localeCookie(context) {
    const found = (await context.cookies()).filter(
        ({ name }) => name === 'locale',
    );
    assert.equal(found.length, 1, 'one cookie for the language, not two');
    assert.equal(
        found[0].httpOnly,
        false,
        'the site can write the language cookie from the page',
    );

    return found[0].value;
}

async function language(page, site) {
    const lands = async (path) => {
        await page.goto(`${site.origin}/`);
        assert.equal(page.url(), site.origin + path, 'where / leads now');
    };
    const choose = async (code) => {
        await page.locator(`header a[hreflang="${code}"]`).first().click();
        await page.waitForURL(`**/${code}`);
        await page.locator(`html[lang="${code}"]`).waitFor();
    };

    await page.goto(`${site.origin}/bn`);
    await choose('en');
    assert.equal(await localeCookie(page.context()), 'en');
    await lands('/en');

    // The sign-in page keeps the language with a POST; the link of the website must still be able to change it after that.
    await page.goto(`${site.origin}/app/sign-in`);
    const kept = page.waitForResponse(
        (answer) =>
            answer.request().method() === 'POST' &&
            new URL(answer.url()).pathname === '/locale',
    );
    await page.getByText('বাংলা', { exact: true }).first().click();
    await kept;
    await page.locator('html[lang="bn"]').waitFor();
    assert.equal(await localeCookie(page.context()), 'bn');
    await lands('/bn');
    await choose('en');
    assert.equal(await localeCookie(page.context()), 'en');
    await lands('/en');
}

async function back(page, site) {
    await page.goto(`${site.origin}/bn`);
    await heading(page).waitFor();
    const home = await heading(page).innerText();
    await openFromMenu(page, '/bn/faq');
    // To another surface and back: the browser then asks for the page again, or takes it from what it kept.
    await page.goto(`${site.origin}/app/sign-in`);
    await page.goBack();
    await page.waitForURL('**/bn/faq');
    await heading(page).waitFor();
    await page.goBack();
    await page.waitForURL('**/bn');
    await heading(page).filter({ hasText: home }).waitFor();
    assert.doesNotMatch(
        await page.locator('body').innerText(),
        /^\s*\{"component"/,
        'raw JSON in place of the page',
    );
}

async function head(page, site) {
    const holds = async (path) => {
        await page.waitForFunction(
            (address) =>
                document.querySelector('link[rel="canonical"]')?.href ===
                address,
            site.origin + path,
        );
        const counts = await page.evaluate(() =>
            [
                'head title',
                'link[rel="canonical"]',
                'meta[name="description"]',
            ].map((tag) => document.querySelectorAll(tag).length),
        );
        assert.deepEqual(
            counts,
            [1, 1, 1],
            `title, canonical and description on ${path}`,
        );
    };

    await page.goto(`${site.origin}/bn`);
    await heading(page).waitFor();
    await holds('/bn');
    await openFromMenu(page, '/bn/services');
    await holds('/bn/services');
    await openFromMenu(page, '/bn/blog');
    await holds('/bn/blog');
}

async function lowData(page, site) {
    const asked = [];
    page.on('request', (request) => {
        const { pathname } = new URL(request.url());
        if (['font', 'image'].includes(request.resourceType())) {
            asked.push(pathname);
        }
    });
    const fontOf = () =>
        page.evaluate(() => getComputedStyle(document.body).fontFamily);
    await page
        .context()
        .addCookies([
            { name: 'dorodi_low_data', value: '1', url: site.origin },
        ]);

    for (const path of ['/bn', '/bn/doctors', '/bn/videos']) {
        await page.goto(site.origin + path);
        await heading(page).waitFor();
        // To the end of the page: pictures further down are asked for only when they come near.
        await page.evaluate(async () => {
            for (let y = 0; y < document.body.scrollHeight; y += 400) {
                window.scrollTo(0, y);
                await new Promise((resolve) => setTimeout(resolve, 60));
            }
        });
        await page.waitForLoadState('networkidle');
        assert.match(await fontOf(), /^system-ui/, `the font of ${path}`);
    }
    assert.deepEqual(
        asked.filter((path) => path.endsWith('.woff2')),
        [],
        'fonts asked for in low data',
    );
    assert.deepEqual(
        asked.filter(
            (path) => path.includes('media/') && !/\/(480|small)$/.test(path),
        ),
        [],
        'pictures other than the smallest copy',
    );
    assert.ok(
        asked.some((path) => path.endsWith('/480')),
        'the pages do show pictures in low data',
    );

    // Switched off on the page itself: the web font comes back without a new page.
    await page.evaluate(() => void (window.sameDocument = true));
    const font = page.waitForRequest((request) =>
        request.url().endsWith('.woff2'),
    );
    await page
        .locator('footer')
        .getByRole('button', { name: LOW_DATA })
        .click();
    await font;
    assert.doesNotMatch(
        await fontOf(),
        /^system-ui/,
        'the font after low data',
    );
    assert.equal(
        await page.evaluate(() => window.sameDocument),
        true,
        'the switch loaded a new page',
    );
}

async function largeText(page, site) {
    await page.goto(`${site.origin}/bn`);
    const button = page
        .locator('footer')
        .getByRole('button', { name: LARGE_TEXT });
    await button.click();
    await page.locator('html.large-text').waitFor();
    await button.click();
    await page.locator('html:not(.large-text)').waitFor();
}

async function noCookie(page, site) {
    const answers = [];
    page.on('response', (answer) => {
        if (new URL(answer.url()).origin === site.origin) {
            answers.push(answer);
        }
    });
    for (const path of [
        '/',
        '/en/doctors?q=a',
        '/bn/videos',
        '/bn/legal/consent',
        '/bn/no-such-page',
    ]) {
        await page.goto(site.origin + path);
        await heading(page).waitFor();
    }
    await openFromMenu(page, '/bn/faq');
    await page.waitForLoadState('networkidle');

    const setting = [];
    for (const answer of answers) {
        const headers = await answer.headersArray();
        if (headers.some(({ name }) => name.toLowerCase() === 'set-cookie')) {
            setting.push(answer.url());
        }
    }
    assert.deepEqual(setting, [], 'answers of the website that set a cookie');
    // Nor does a script of the page write one, the theme included: a visitor without a choice has no cookie at all.
    assert.deepEqual(
        (await page.context().cookies()).map(({ name }) => name),
        [],
        'cookies kept',
    );
}

/** Decision 7: every page is asked for again, and a page that did not change costs a visitor no bytes. */
async function unchanged(page, site) {
    for (const path of [
        '/bn',
        '/bn/services',
        '/bn/blog',
        '/bn/doctors',
        '/bn/videos',
    ]) {
        const first = await page.request.get(site.origin + path);
        assert.equal(first.status(), 200, path);
        const again = await page.request.get(site.origin + path, {
            headers: { 'If-None-Match': first.headers().etag },
        });
        assert.equal(again.status(), 304, `${path}, asked with its own tag`);
    }
}

/** Without a real directory the list says that it is being prepared; with one the way leads to the sign-in. */
async function doctors(page, site) {
    await page.goto(`${site.origin}/bn`);
    await heading(page).waitFor();
    await openFromMenu(page, '/bn/doctors');
    const profile = page.locator('main a[href^="/bn/doctors/"]').first();
    await profile.click();
    await page.waitForURL(/\/bn\/doctors\/[0-9a-f-]{36}$/);
    await heading(page).waitFor();
    await page
        .locator('main a[href="/app"], main a[href^="/app/"]')
        .first()
        .click();
    await page.waitForURL('**/app/sign-in');
    await heading(page).waitFor();
}

/**
 * The middle of five first visits, each with an empty cache; the numbers go to nfr03.json and, on GitHub, into the summary of
 * the job. A page that does not open stops here at the time limit of the journey, whatever ready-rule.mjs says about slow.
 */
async function ready(page, site, write) {
    const rule = readyRule(process.env);
    const measured = {};
    for (const path of ['/bn', '/bn/doctors']) {
        const times = [];
        for (let load = 0; load < LOADS; load++) {
            const context = await page
                .context()
                .browser()
                .newContext({
                    viewport: { width: 360, height: 780 },
                    isMobile: true,
                    hasTouch: true,
                });
            const phone = await context.newPage();
            const wire = await context.newCDPSession(phone);
            // "Fast 4G" of the Chrome developer tools: 9 Mbit/s down and 1.5 up, each times 0.9; 60 ms times 2.75.
            await wire.send('Network.enable');
            await wire.send('Network.emulateNetworkConditions', {
                offline: false,
                latency: 165,
                downloadThroughput: (9_000_000 / 8) * 0.9,
                uploadThroughput: (1_500_000 / 8) * 0.9,
            });
            await wire.send('Emulation.setCPUThrottlingRate', { rate: 4 });

            const started = performance.now();
            await phone.goto(site.origin + path, { waitUntil: 'commit' });
            await heading(phone).waitFor();
            await phone.getByRole('button', { name: MENU }).click();
            await phone.getByRole('dialog').waitFor();
            times.push(Math.round(performance.now() - started));
            await context.close();
        }
        measured[path] = {
            loads: times,
            median: times.toSorted((a, b) => a - b)[(LOADS - 1) / 2],
            ceiling: READY_WITHIN_MS,
            rule,
        };
    }
    await write('nfr03.json', `${JSON.stringify(measured, null, 2)}\n`);
    const { failures, warnings, said } = judgeReady(measured, rule);
    console.log(said);
    for (const warning of warnings) {
        // GitHub shows a line of this form at the top of the run.
        console.log(`::warning title=NFR-03::${warning}`);
    }
    if (process.env.GITHUB_STEP_SUMMARY) {
        await appendFile(
            process.env.GITHUB_STEP_SUMMARY,
            `${[said, ...warnings.map((warning) => `\n**Warning:** ${warning}`)].join('\n')}\n`,
        );
    }
    assert.ok(failures.length === 0, failures.join('; '));
}

/** When the block for a page without its scripts was there, and when it was first seen: looked at in every frame. */
function watchBlock() {
    window.notLoaded = { there: null, seen: null };
    const look = () => {
        const block = document.getElementById('not-loaded');
        if (block) {
            window.notLoaded.there ??= performance.now();
        }
        if (block?.checkVisibility({ visibilityProperty: true })) {
            window.notLoaded.seen ??= performance.now();
        }
        requestAnimationFrame(look);
    };
    look();
}

/** The texts a screen reader is given, the names of the links among them. */
async function readAloud(page) {
    const wire = await page.context().newCDPSession(page);
    const { nodes } = await wire.send('Accessibility.getFullAXTree');

    return nodes
        .filter(({ ignored }) => !ignored)
        .map(({ name }) => name?.value ?? '')
        .join('\n');
}

/** A page whose script files never come says so after eight seconds; one whose files are slow, or as usual, never does. */
async function notLoaded(page, site) {
    const SCRIPTS = '**/build/assets/*.js';
    await page.setViewportSize({ width: 360, height: 780 });
    await page.addInitScript(watchBlock);
    const block = page.locator('#not-loaded');
    const seen = () => page.evaluate(() => window.notLoaded.seen);
    const words = {
        '/bn': [
            'এটি লোড করা যায়নি। সংযোগ দেখে আবার চেষ্টা করুন।',
            'পাতাটি আবার লোড করুন',
        ],
        '/en/doctors?q=rahman': [
            'We could not load this. Check your connection and try again.',
            'Reload the page',
        ],
        '/app/sign-in': [
            'এটি লোড করা যায়নি। সংযোগ দেখে আবার চেষ্টা করুন।',
            'পাতাটি আবার লোড করুন',
        ],
    };

    for (const [path, [message, again]] of Object.entries(words)) {
        await page.route(SCRIPTS, (route) => route.abort());
        await page.goto(site.origin + path);
        await block.waitFor();
        const waited = await page.evaluate(
            () => window.notLoaded.seen - window.notLoaded.there,
        );
        assert.ok(waited > 7_500, `${path}, seen after ${waited} ms`);
        assert.ok((await block.innerText()).includes(message), path);
        for (const link of await block.locator('a').all()) {
            const box = await link.boundingBox();
            assert.ok(box.height >= 44, `a link of ${path} is 44 px high`);
            assert.ok(box.x >= 0 && box.x + box.width <= 360, 'inside 360 px');
        }
        assert.equal(
            await block.locator('a[href="tel:999"]').count(),
            1,
            'the emergency number',
        );

        // The connection is back: the link opens the very same address, and the page is there.
        await page.unroute(SCRIPTS);
        await page.getByRole('link', { name: again }).click();
        await heading(page).waitFor();
        assert.equal(page.url(), site.origin + path);
        assert.equal(await block.isVisible(), false, `${path}, loaded`);
        assert.equal(await seen(), null, `${path}: seen on a page that loads`);
        assert.ok(!(await readAloud(page)).includes(message), 'never read');
    }

    // The scripts are slow: none of them comes in the first seconds.
    const from = performance.now() + SCRIPTS_LATE_MS;
    await page.route(SCRIPTS, async (route) => {
        await new Promise((resolve) =>
            setTimeout(resolve, Math.max(0, from - performance.now())),
        );
        await route.continue();
    });
    await page.goto(`${site.origin}/bn/faq`, { waitUntil: 'commit' });
    await heading(page).waitFor();
    assert.ok(performance.now() > from, 'the scripts were held back');
    assert.equal(await seen(), null, 'seen while the scripts are on their way');
}

/**
 * From the website into another area come two more files: where the areas are found, and the list of the pages and words of this
 * one. When either does not arrive (no line, an error, an old name after a release), the page stays, says so, and the next press
 * opens the area.
 */
async function otherArea(page, site) {
    const AREAS = '**/build/assets/work-areas-*.js';
    const PATIENT = '**/build/assets/patient-*.js';
    const ways = {
        '/bn': [
            'এটি খোলা যায়নি। একটু পরে আবার চেষ্টা করুন।',
            (route) => route.abort('internetdisconnected'),
        ],
        '/en': [
            'This could not be opened. Please try again in a moment.',
            (route) => route.fulfill({ status: 500, body: 'no' }),
        ],
        '/bn/faq': [
            'এটি খোলা যায়নি। একটু পরে আবার চেষ্টা করুন।',
            (route) => route.fulfill({ status: 404, body: 'gone' }),
        ],
        '/en/faq': [
            'This could not be opened. Please try again in a moment.',
            (route) => route.abort('internetdisconnected'),
            PATIENT,
        ],
    };

    for (const [path, [message, fail, file = AREAS]] of Object.entries(ways)) {
        const visitor = await page
            .context()
            .browser()
            .newContext({
                viewport: { width: 1440, height: 900 },
            });
        const own = await visitor.newPage();
        let asked = 0;
        await own.route(file, (route) => {
            asked++;
            return fail(route);
        });
        await own.goto(site.origin + path);
        await heading(own).waitFor();
        const title = await heading(own).innerText();
        await own.waitForLoadState('networkidle');
        assert.equal(asked, 0, `${path}: a visitor does not load the list`);

        const signIn = own.locator('header a[href^="/app"]').first();
        await signIn.click();
        await own.getByText(message).first().waitFor();
        assert.ok(asked > 0, `${path}: the list was asked for`);
        assert.equal(await heading(own).innerText(), title, 'the page stays');
        assert.equal(own.url(), site.origin + path, 'and so does its address');

        // The line is back: one press.
        await own.unroute(file);
        await signIn.click();
        await own.waitForURL('**/app/sign-in');
        await heading(own).waitFor();
        assert.doesNotMatch(
            await own.locator('body').innerText(),
            /\b(?:auth|nav|common|feedback)\.[a-z_]+\.[a-z_]+/,
            'a key in place of a word',
        );
        await visitor.close();
    }
}

/** Each entry: what it proves, and the walk. `write(name, text)` puts a file into the evidence folder. */
export const pageJourneys = [
    ['a chosen language holds, and the site can always change it', language],
    ['the back button shows the page, never raw data', back],
    ['one title, one address and one description, also after a click', head],
    ['low data asks for no font and only the smallest pictures', lowData],
    ['large text goes on and off', largeText],
    ['the website sets no cookie', noCookie],
    ['from the home page to a doctor and on to the sign-in', doctors],
    ['a phone on 4G can use the page (NFR-03)', ready],
    ['a page that did not change is not sent again', unchanged],
    ['a page whose scripts never come says so', notLoaded],
    ['a part of another area that does not come', otherArea],
];
