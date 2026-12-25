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
 * (JS 328,256 in 65 files, CSS 20,136, six Hind Siliguri files 263,640), plus about 10 %. A later
 * WP that crosses it says why in its plan, or trims.
 */
const TRANSFER_BUDGET = 680_000;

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
