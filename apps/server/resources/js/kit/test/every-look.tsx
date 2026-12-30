// One page in every look it has: a phone and a desk, Bangla and English, Light and Night, and the phone with large text. Nothing past the
// edge, axe with the real colours, nothing too small to press.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';

export function everyLookOf(pages: [string, ReactElement][]): void {
    describe.each(pages)('%s', (_name, element) => {
        it.each(
            combinations.flatMap((mode) =>
                [360, 1440].map((width) => ({ ...mode, width })),
            ),
        )('fits and reads: $width $locale $theme', async (mode) => {
            const { width, locale, theme } = mode;
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            const small = [
                ...document.querySelectorAll<HTMLElement>(
                    'main :is(a[href], textarea, select)',
                ),
            ].filter(
                (one) =>
                    one.checkVisibility() &&
                    one.getBoundingClientRect().height < 43.5,
            );
            expect(small.map((one) => one.textContent)).toEqual([]);
        });

        it.each(['bn', 'en'] as const)(
            '360 wide with large text, %s',
            async (locale) => {
                await renderNarrow(element, { locale });
                await expectFitsNarrow();
            },
        );
    });
}
