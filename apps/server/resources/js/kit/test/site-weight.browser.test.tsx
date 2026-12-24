// The scripts, words, styles and fonts of the first Bangla view of a public page on a phone (plan-WP-10 decision 33,
// measure 1): the home page and the two video pages, normal and in low data. The browser says which font files it
// fetched, Node weighs the files of the production build as they travel. HTML and pictures: SitePageBytesTest.
import type { ReactElement } from 'react';
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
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

/** WP-06's own ceiling, not crossed; low data goes without the fonts. */
const CEILING = { normal: 680_000, lowData: 430_000 };

const PAGES: Record<string, () => ReactElement> = {
    'website/home': () => <Home {...siteContentProps('bn').home} />,
    'website/videos': () => <Videos {...siteVideosProps('bn')} />,
    'website/video': () => <Video {...siteVideoProps('bn')} />,
};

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
