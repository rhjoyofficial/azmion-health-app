// The footer of the website in a real browser (lead decision G5): the brand on a row of its own up to the
// desktop width, nothing outside the page, columns that fold on a phone and are open from 768 px, one
// copy of every link, and the call to 999 always in sight.
import { within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import { WebsiteFooter } from './website-footer';

/** Four full columns with the longest words there are. */
const columns = [
    [
        'nav.footer.col.service',
        'nav.website.find_doctor',
        'nav.website.services',
        'nav.website.how_it_works',
    ],
    ['nav.footer.col.company', 'nav.footer.about', 'nav.footer.partners'],
    [
        'nav.footer.col.help',
        'nav.website.faq',
        'nav.website.blog',
        'nav.footer.verify_rx',
    ],
    ['nav.footer.col.legal', 'nav.footer.legal', 'nav.footer.consent'],
].map(([titleKey, ...labels]) => ({
    titleKey: titleKey!,
    links: labels.map((labelKey) => ({ href: `/x/${labelKey}`, labelKey })),
}));
const LINKS = columns.flatMap((column) => column.links).length;

const footer = () => document.querySelector('footer')!;
const nav = () => footer().querySelector('nav')!;
const call = () => footer().querySelector('a[href="tel:999"]')!;
const seenLinks = () =>
    [...nav().querySelectorAll('a')].filter((link) => link.checkVisibility());

async function show(
    width: number,
    locale: Locale = 'bn',
    largeText = false,
    theme: 'light' | 'dark' = 'light',
) {
    await page.viewport(width, 900);
    const shared = siteProps(locale);

    return renderKitPage(
        <main>
            <h1>Page</h1>
            <WebsiteFooter
                columns={columns}
                languageHrefs={{ bn: '/bn', en: '/en' }}
            />
        </main>,
        {
            locale,
            theme,
            props: {
                sidebar: undefined,
                sampleMode: true,
                prefs: { ...shared.prefs, theme, large_text: largeText },
            },
        },
    );
}

beforeEach(() => page.viewport(1280, 900));

describe.each(['bn', 'en'] as const)('%s', (locale) => {
    describe.each([false, true])('large text %s', (largeText) => {
        it.each([320, 360, 390, 767, 768, 900, 1023])(
            '%i px: the brand has its own row, and nothing leaves the page',
            async (width) => {
                await show(width, locale, largeText);

                expectFits(width);
                expect(
                    nav().getBoundingClientRect().top,
                ).toBeGreaterThanOrEqual(call().getBoundingClientRect().bottom);
                expect(call().checkVisibility()).toBe(true);
                // No two columns stand on each other.
                const boxes = [...nav().querySelectorAll('a, h2')]
                    .filter((element) => element.checkVisibility())
                    .map((element) => element.getBoundingClientRect());
                for (const [index, a] of boxes.entries()) {
                    for (const b of boxes.slice(index + 1)) {
                        expect(
                            a.right <= b.left + 0.5 ||
                                b.right <= a.left + 0.5 ||
                                a.bottom <= b.top + 0.5 ||
                                b.bottom <= a.top + 0.5,
                        ).toBe(true);
                    }
                }
            },
        );
    });
});

describe('on a phone', () => {
    it('every column is folded, its heading stays a heading, and a press opens it', async () => {
        await show(390, 'en');
        const folds = [...nav().querySelectorAll('details')];

        expect(folds).toHaveLength(4);
        expect(folds.filter((fold) => fold.open)).toEqual([]);
        expect(seenLinks()).toEqual([]);
        expect(
            within(nav()).getAllByRole('heading', { level: 2 }),
        ).toHaveLength(4);
        for (const summary of nav().querySelectorAll('summary')) {
            expect(summary.querySelector('h2')).not.toBeNull();
            expect(summary.getBoundingClientRect().height).toBeGreaterThan(
                43.9,
            );
        }

        await userEvent.click(nav().querySelectorAll('summary')[2]!);
        expect(seenLinks()).toHaveLength(3);
        for (const link of seenLinks()) {
            expect(link.getBoundingClientRect().height).toBeGreaterThan(43.9);
        }
        expectFits(390);
        await expectNoAxeViolationsAll();
    });

    it('opens from the keyboard', async () => {
        await show(390, 'en');
        nav().querySelector('summary')!.focus();
        await userEvent.keyboard('{Enter}');

        expect(seenLinks()).toHaveLength(3);
    });

    it.each(['light', 'dark'] as const)(
        'axe with contrast, %s',
        async (theme) => {
            await show(390, 'bn', false, theme);

            await expectNoAxeViolationsAll();
        },
    );
});

it('from 768 px every column is open and nothing folds; each link is there once', async () => {
    await show(767, 'en');
    expect(nav().querySelectorAll('a')).toHaveLength(LINKS);

    // The same page, turned on its side.
    await page.viewport(768, 900);
    await expect.poll(() => seenLinks().length).toBe(LINKS);
    expect(nav().querySelectorAll('a')).toHaveLength(LINKS);
    expect(nav().querySelector('summary')).toBeNull();
    expect(within(nav()).getAllByRole('heading', { level: 2 })).toHaveLength(4);
});
