// Every look of a page of WP-19 in the real browser: light and dark, Bangla and English, on a phone of 360 and on 1440, with axe and its
// contrast rule on, and the phone once more with text of 130 % and targets for a finger. A page is tested from the folder of its own area:
// it gets the words its area loads and no others (area-words.ts). For tests only.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from './browser-pages';
import { expectNoAxeViolationsAll } from './browser-setup';
import { expectFits, shoot } from './browser-shots';

export const viewer = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

/** What can be pressed in the page and is lower than a finger. A radio button of the kit is measured with its row. */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>(
            'main button, main a[href], main select, main textarea',
        ),
    ]
        .map((one) =>
            ['radio', 'checkbox'].includes(one.getAttribute('role') ?? '')
                ? (one.parentElement ?? one)
                : one,
        )
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
}

export function everyLook(
    pages: Record<string, { url: string; node: ReactElement }>,
): void {
    describe.each(Object.entries(pages))('%s', (name, { url, node }) => {
        it.each(
            combinations.flatMap((look) =>
                [360, 1440].map((width) => ({ ...look, width })),
            ),
        )('$theme, $locale, $width', async ({ theme, locale, width }) => {
            await page.viewport(width, 900);
            await renderKitPage(node, { theme, locale, url, props: viewer });

            expectFits(width);
            await expectNoAxeViolationsAll();
            await shoot(
                `W19-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        });

        it.each(['bn', 'en'] as const)(
            'fits 360 with text of 130 %%, targets for a finger, %s',
            async (locale) => {
                await page.viewport(360, 800);
                await renderKitPage(node, {
                    locale,
                    url,
                    props: viewer,
                    largeText: true,
                });

                expectFits(360);
                expect(tooSmall()).toEqual([]);
            },
        );
    });
}
