// The journeys of the public website: a real browser against a real, served app (plan-WP-10 decision 42, part S).
//   SITE_ORIGIN=http://127.0.0.1:58010 pnpm test:site
// Two starters serve the app and call this file: scripts/site-journeys.ps1 (this PC, the last step of check.ps1) and
// scripts/ci-site-journeys.sh (CI). Both run exactly these journeys. A new journey is one more line in `journeys`.
// A broken journey stops there, the others still run, and it exits 1. It writes journeys.json (what ran), hosts.txt (every
// host a page asked), nfr03.json (the time to a usable page) and a failed-<number>.png of each broken journey into SITE_EVIDENCE_DIR (default: the git-ignored storage/site-journeys).
import assert from 'node:assert/strict';
import { mkdir, readdir, rm, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { pageJourneys } from './page-journeys.mjs';
import { videoJourney } from './video-journey.mjs';

if (!process.env.SITE_ORIGIN) {
    console.error(
        'SITE_ORIGIN is not set: start this through scripts/site-journeys.ps1 or scripts/ci-site-journeys.sh.',
    );
    process.exit(1);
}

const site = new URL(process.env.SITE_ORIGIN);
const evidenceDir = resolve(
    process.env.SITE_EVIDENCE_DIR ||
        fileURLToPath(new URL('../../storage/site-journeys', import.meta.url)),
);
const hosts = new Set();

const journeys = [
    [
        'the bare address opens the Bangla home page',
        async (page) => {
            const answer = await page.goto(`${site.origin}/`);

            assert.equal(answer.status(), 200, 'the status of the home page');
            assert.equal(
                page.url(),
                `${site.origin}/bn`,
                'where a visitor without a cookie lands',
            );
            // The heading is drawn by the page's own script: a missing or broken build never shows it.
            await page.getByRole('heading', { level: 1 }).waitFor();
        },
    ],
    ...pageJourneys.map(([name, walk]) => [
        name,
        (page) =>
            walk(page, site, (file, text) =>
                writeFile(`${evidenceDir}/${file}`, text),
            ),
    ]),
    // In a browser of its own: the installed Google Chrome, for the codecs of the film.
    [
        'a health video plays piece by piece, and a phone gets the small file',
        () => videoJourney(site),
    ],
];

// Every host a page asks, sockets included. An address without a host (data:, blob:) leaves the browser for nobody.
function recordHosts(context, asked) {
    const record = (address) => {
        const { host } = new URL(address);
        if (host) {
            asked.add(host);
            hosts.add(host);
        }
    };

    context.on('request', (request) => record(request.url()));
    context.on('page', (page) =>
        page.on('websocket', (socket) => record(socket.url())),
    );
}

// Each journey is a new visitor: its own context, so no cookie or cache of the one before.
async function run(browser, [name, journey], number) {
    const context = await browser.newContext();
    context.setDefaultTimeout(30_000);
    const asked = new Set();
    recordHosts(context, asked);
    const page = await context.newPage();
    const started = performance.now();
    const result = { name, passed: false, seconds: 0 };

    try {
        await journey(page);
        assert.deepEqual(
            [...asked].filter((host) => host !== site.host),
            [],
            'hosts other than the served one that a page asked',
        );
        result.passed = true;
    } catch (error) {
        result.error = error.message;
        await page
            .screenshot({
                path: `${evidenceDir}/failed-${number}.png`,
                timeout: 5_000,
            })
            .catch(() => {});
    } finally {
        result.seconds = Math.round((performance.now() - started) / 100) / 10;
        await context.close().catch(() => {});
    }

    return result;
}

// A page that hangs must not hold the gate: past this, the run has failed.
setTimeout(() => {
    console.error('FAILED: the journeys took longer than 10 minutes.');
    process.exit(1);
}, 600_000).unref();

await mkdir(evidenceDir, { recursive: true });
for (const old of await readdir(evidenceDir)) {
    if (/^(journeys\.json|hosts\.txt|nfr03\.json|failed.*\.png)$/.test(old)) {
        await rm(`${evidenceDir}/${old}`, { force: true });
    }
}

const browser = await chromium.launch();
const results = [];

for (const [index, journey] of journeys.entries()) {
    const result = await run(browser, journey, index + 1);
    results.push(result);
    console.log(
        `${result.passed ? 'ok' : 'FAILED'}  ${result.name} (${result.seconds} s)`,
    );
    if (!result.passed) {
        console.error(result.error);
    }
}

await browser.close();
await writeFile(
    `${evidenceDir}/journeys.json`,
    `${JSON.stringify({ origin: site.origin, planned: journeys.length, results }, null, 2)}\n`,
);
await writeFile(
    `${evidenceDir}/hosts.txt`,
    `${[...hosts].sort((a, b) => a.localeCompare(b)).join('\n')}\n`,
);

const passed = results.filter((result) => result.passed).length;
console.log(
    `Site journeys: ${passed} of ${journeys.length} passed. Evidence: ${evidenceDir}`,
);
process.exitCode = passed === journeys.length ? 0 : 1;
