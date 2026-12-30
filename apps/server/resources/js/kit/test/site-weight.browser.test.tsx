// The scripts, words, styles and fonts of the first Bangla view of a public page on a phone (plan-WP-10 decision 33,
// measure 1): the home page and the two video pages, normal and in low data. The browser says which font files it
// fetched, Node weighs the files of the production build as they travel. HTML and pictures: SitePageBytesTest.
import type { ReactElement } from 'react';
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { wordSurfaceOf } from '@/kit/i18n/surfaces';
import Home from '@/pages/website/home';
import Video from '@/pages/website/video';
import Videos from '@/pages/website/videos';
import {
    renderKitPage,
    siteContentProps,
    siteVideoProps,
    siteVideosProps,
} from './browser-pages';
import { kitCommands } from './browser-setup';
import { siteProps } from './site-props';

/**
 * The script a page of the website starts, packed, without its words (NFR-03): a phone reads and runs it before
 * anything shows. The start before the split was 247,564 (home) and 255,313 (doctors) in 36 files; on 27 Dec 2026, without
 * the lists of the other areas (work-areas.ts), 175,212 and 204,919. A page that goes over names what a visitor needs it for.
 */
const START_CEILING = 206_000;
/** With a search field or a small form, and without the calendar and the choices of the filter of the doctors. */
const FORM_START_CEILING = 190_000;
/** The one page of the website with a calendar. */
const WITH_CALENDAR = ['website/doctors'];
/** The first page of most visitors has no form and stays lighter. */
const HOME_START_CEILING = 176_000;
const START_FILES = 13;

/**
 * Just over the heaviest of the three, the list of the videos: 492,245 and 229,753 on 27 Dec 2026. Low data goes without
 * the fonts.
 */
const CEILING = { normal: 495_000, lowData: 232_000 };

const PAGES: Record<string, () => ReactElement> = {
    'website/home': () => <Home {...siteContentProps('bn').home} />,
    'website/videos': () => <Videos {...siteVideosProps('bn')} />,
    'website/video': () => <Video {...siteVideoProps('bn')} />,
};

/** Every page file of the website, so that a new page is under the ceiling from its first day. */
const SITE_PAGES = Object.keys(
    import.meta.glob('/resources/js/pages/website/*.tsx'),
)
    .filter((file) => !file.includes('.test.'))
    .map((file) => `website/${file.split('/').pop()!.slice(0, -4)}`)
    .filter((name) => wordSurfaceOf(name) === 'site');

function fetchedFonts(): string[] {
    return [
        ...new Set(
            performance
                .getEntriesByType('resource')
                .map((entry) => entry.name.split('?')[0]!.split('/').pop()!)
                .filter((name) => name.endsWith('.woff2')),
        ),
    ].sort();
}

async function weigh(name: string, lowData: boolean) {
    const view = await renderKitPage(PAGES[name]!(), {
        locale: 'bn',
        props: {
            sidebar: undefined,
            prefs: { ...siteProps('bn').prefs, low_data: lowData },
        },
    });
    await document.fonts.ready;
    const weight = await kitCommands.pageWeight(name, 'bn', fetchedFonts());
    view.unmount();

    return weight;
}

// One test, in this order: a font fetched once stays in the document, so "none" is seen before the first normal view, and
// the normal numbers of the video pages hold the fonts of the pages before them too (never less than the truth).
it('holds the first Bangla view of the home page and the video pages under the two ceilings', async () => {
    await page.viewport(360, 780);
    document.documentElement.dataset.lowData = '';

    const record: Record<string, unknown> = {};
    for (const [mode, lowData] of [
        ['lowData', true],
        ['normal', false],
    ] as const) {
        for (const name of Object.keys(PAGES)) {
            const weight = await weigh(name, lowData);
            record[`${name} ${mode}`] = {
                transfer: weight.total.transfer,
                ceiling: CEILING[mode],
                js: weight.js,
                css: weight.css,
                fonts: weight.fonts,
            };

            expect(weight.words, name).toEqual(
                expect.arrayContaining(['site', 'nav']),
            );
            expect(
                weight.fonts.names.some((font) => font.includes('bengali')),
                name,
            ).toBe(!lowData);
            expect(
                weight.total.transfer,
                `${name} ${mode}`,
            ).toBeLessThanOrEqual(CEILING[mode]);
        }
    }

    await kitCommands.writeEvidence(
        'site-weight.json',
        `${JSON.stringify(record, null, 4)}\n`,
        'utf8',
        'wp-10',
    );
});

it('starts little script on every page of the website, and nothing of a work area', async () => {
    expect(SITE_PAGES).toEqual(
        expect.arrayContaining(['website/home', 'website/doctors']),
    );

    const record: Record<string, unknown> = {};
    for (const name of SITE_PAGES) {
        const { start } = await kitCommands.pageWeight(name, 'bn', []);
        record[name] = start;
    }
    await kitCommands.writeEvidence(
        'site-start.json',
        `${JSON.stringify(record, null, 4)}\n`,
        'utf8',
        'wp-10',
    );

    for (const [name, start] of Object.entries(record) as [
        string,
        { files: number; gzip: number; holds: string[] },
    ][]) {
        expect.soft(start.holds, name).toEqual([]);
        expect
            .soft(start.gzip, name)
            .toBeLessThanOrEqual(
                name === 'website/home'
                    ? HOME_START_CEILING
                    : WITH_CALENDAR.includes(name)
                      ? START_CEILING
                      : FORM_START_CEILING,
            );
        expect.soft(start.files, name).toBeLessThanOrEqual(START_FILES);
    }
});
