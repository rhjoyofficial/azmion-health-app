// R16 / plan-WP-06 "Proof" (verifier round 1, MEDIUM 1): the bytes of the first Bangla patient-web
// page view, the baseline later WPs are measured against. The browser renders the patient layout
// in Bangla and reports which font files it really fetched; Node weighs the production gallery
// build (entry, page chunk and their imports, CSS, the Bangla word files of the patient area, those
// fonts; scripts and CSS gzipped, fonts as woff2). The record lands in evidence/wp-06/page-weight.json.
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import PatientLayoutDemo from '@/pages/dev/ui-kit/layouts/patient';
import { renderKitPage } from './browser-pages';
import { kitCommands } from './browser-setup';

/**
 * Ceiling over the baseline (bytes over the wire, HTML not counted): 612,032 measured 13 Dec 2026
 * (JS 328,256 in 65 files, CSS 20,136, six Hind Siliguri files 263,640), 585,594 on 27 Dec 2026. A later
 * WP that crosses it says why in its plan, or trims.
 */
const TRANSFER_BUDGET = 590_000;

it('weighs the first Bangla patient-web page view', async () => {
    await page.viewport(360, 780);
    await renderKitPage(
        <PatientLayoutDemo
            state="filled"
            switches={{ lang: null, theme: null, digits: null }}
        />,
        {
            locale: 'bn',
            url: '/dev/ui-kit/layouts/patient',
            props: { state: 'filled' },
        },
    );
    await document.fonts.ready;

    const fonts = [
        ...new Set(
            performance
                .getEntriesByType('resource')
                .map((entry) => entry.name.split('?')[0]!.split('/').pop()!)
                .filter((name) => name.endsWith('.woff2')),
        ),
    ].sort();

    expect(fonts.some((name) => name.includes('bengali'))).toBe(true);

    const weight = await kitCommands.pageWeight(
        'dev/ui-kit/layouts/patient',
        'bn',
        fonts,
        // The gallery page loads every word file; a page of the patient area loads those of its area.
        'patient/home',
    );
    // No run timestamp (verifier round 2, LOW 4): the same build gives the same file.
    const record = {
        ...weight,
        page: 'dev/ui-kit/layouts/patient (bn, Light, 360 px)',
        note: 'Production gallery build. JS and CSS gzip -9, fonts are woff2 as served. The server HTML is not counted.',
        budget: TRANSFER_BUDGET,
    };
    await kitCommands.writeEvidence(
        'page-weight.json',
        `${JSON.stringify(record, null, 4)}\n`,
        'utf8',
    );

    expect(weight.js.files).toBeGreaterThan(1);
    // The words of an account are the largest file of the area: a count without them is not a page view.
    expect(weight.words).toEqual(expect.arrayContaining(['accounts', 'nav']));
    expect(weight.total.transfer).toBeLessThanOrEqual(TRANSFER_BUDGET);
});

/**
 * The script the first page of a patient and of the staff starts, packed, without its words. Measured on the build before the
 * lists of pages and words left the first script of the website (27 Dec 2026): what a visitor saves, nobody else pays.
 *
 * 2 Jan 2027: down to what is reached, 230,100 for the staff and 217,542 for a patient, each to the next hundred and 200 more, because two
 * builds of the same tree differ a little. The menus and the names beside a folded menu come later (kit/navigation/later.ts), and the guard
 * around every page (kit/theme/page-guard.tsx, half a kB) is in it: without it one broken part leaves the whole page white.
 */
const SIGNED_IN_START = {
    'patient/home': 217_800,
    'admin/home': 230_300,
};

it('starts no more script on a signed-in page than before', async () => {
    const started: Record<string, { files: number; gzip: number }> = {};
    for (const name of Object.keys(SIGNED_IN_START)) {
        const { files, gzip } = (await kitCommands.pageWeight(name, 'bn', []))
            .start;
        started[name] = { files, gzip };
    }
    await kitCommands.writeEvidence(
        'signed-in-start.json',
        `${JSON.stringify(started, null, 4)}\n`,
        'utf8',
    );

    for (const [name, ceiling] of Object.entries(SIGNED_IN_START)) {
        expect.soft(started[name]!.gzip, name).toBeLessThanOrEqual(ceiling);
    }
});

// What places a window beside its button is 10 kB, and nobody needs it before a menu is opened: the menu of an account and the names
// beside a folded menu come when the page stands (kit/navigation/later.ts). Until 2 Jan 2027 they were in the start: 248,595 for admin/home.
it.each(Object.keys(SIGNED_IN_START))(
    'starts %s without what only an open menu needs',
    async (name) => {
        const { start } = await kitCommands.pageWeight(name, 'bn', []);

        expect(start.names).not.toContain('floating');
    },
);

// The day of a doctor saves nothing, so it starts without the codes of the second step and the toast: 285,236 until 2 Jan 2027.
it('starts the home of the console without what only a save needs', async () => {
    const { start } = await kitCommands.pageWeight('console/home', 'bn', []);

    for (const part of ['floating', 'toast', 'code-step', 'step-up-dialog']) {
        expect.soft(start.names).not.toContain(part);
    }
});

// The build puts the parts of the website into one file, "site", with everything they need and no group above has. One shared part
// among them, and a signed-in page loads the whole file: 15.4 kB until 28 Dec 2026.
it.each(['patient/home', 'console/home', 'admin/home'])(
    'does not load the parts of the website on %s',
    async (name) => {
        const { start } = await kitCommands.pageWeight(name, 'bn', []);

        expect(start.names).toEqual(
            expect.arrayContaining(['app', 'start', 'frame', 'work-areas']),
        );
        expect(
            start.names,
            'what this page shares with the website belongs into the group "frame" of vite.config.ts',
        ).not.toContain('site');
    },
);
