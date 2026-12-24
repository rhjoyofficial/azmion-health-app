// The frame of the website at the widths of the phones people hold (walk of WP-11, finding N1): between 384 and
// 430 px the footer once pressed four columns beside each other, so that words lay on words and the page moved
// sideways. Every word of the bar and of the footer is measured here, the columns closed and open, and one whole page.
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage, siteContentProps } from '@/kit/test/browser-pages';
import { expectFits } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import Home from '@/pages/website/home';

const WIDTHS = [360, 375, 384, 390, 393, 402, 412, 430, 440];

/** What a reader reads or presses; of two that stand in each other only the inner one. */
function seen(root: Element): { name: string; box: DOMRect }[] {
    return [...root.querySelectorAll('a, button, h2, p')]
        .filter(
            (element) =>
                element.checkVisibility() &&
                element.closest('.sr-only') === null &&
                element.querySelector('a, button, h2, p') === null,
        )
        .map((element) => ({
            name: (element.textContent ?? '').trim().slice(0, 40),
            box: element.getBoundingClientRect(),
        }))
        .filter(({ box }) => box.width > 0);
}

/** The words that lie on each other, or leave the page. */
function faults(root: Element, width: number): string[] {
    const all = seen(root);

    return all.flatMap(({ name, box }, index) => [
        ...(box.left < -0.5 || box.right > width + 0.5
            ? [`"${name}" leaves the page`]
            : []),
        ...all
            .slice(index + 1)
            .filter(
                ({ box: other }) =>
                    box.right > other.left + 0.5 &&
                    other.right > box.left + 0.5 &&
                    box.bottom > other.top + 0.5 &&
                    other.bottom > box.top + 0.5,
            )
            .map((other) => `"${name}" lies on "${other.name}"`),
    ]);
}

/** Words wider than the box they stand in, as in a column that is pressed together. */
function cut(root: Element): string[] {
    return [...root.querySelectorAll('a, button, h2, p')]
        .filter(
            (element) =>
                element.checkVisibility() &&
                element.closest('.sr-only') === null &&
                element.scrollWidth > element.clientWidth + 1 &&
                element.clientWidth > 0,
        )
        .map((element) => `"${(element.textContent ?? '').trim()}" is cut`);
}

beforeEach(() => page.viewport(1280, 900));

describe.each(['bn', 'en'] as const)('%s', (locale) => {
    describe.each([false, true])('large text %s', (largeText) => {
        it.each(WIDTHS)(
            '%i px: no word on another in the bar and the footer, and nothing moves sideways',
            async (width) => {
                await page.viewport(width, 800);
                await renderKitPage(
                    <Home {...siteContentProps(locale).home} />,
                    {
                        locale,
                        props: {
                            sidebar: undefined,
                            sampleMode: true,
                            prefs: {
                                ...siteProps(locale).prefs,
                                large_text: largeText,
                            },
                        },
                    },
                );
                await document.fonts.ready;
                const bar = document.querySelector('header')!;
                const footer = document.querySelector('footer')!;

                expectFits(width);
                expect(seen(bar).length).toBeGreaterThanOrEqual(3);
                expect([...faults(bar, width), ...cut(bar)]).toEqual([]);
                expect([...faults(footer, width), ...cut(footer)]).toEqual([]);

                const closed = seen(footer).length;
                footer
                    .querySelectorAll('details')
                    .forEach((fold) => (fold.open = true));
                expect(seen(footer).length).toBeGreaterThan(closed);
                expect([...faults(footer, width), ...cut(footer)]).toEqual([]);
                expectFits(width);
            },
        );
    });
});
