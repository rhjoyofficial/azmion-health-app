// The website's top menu against the room it has (plan-WP-10 decisions 19 and 34, lead decisions K1 and K2).
// The menu grows with the pages that go live, with the language and with large text: the bar shows the
// first links that stand on one line, in both languages the same number, and every link stands in the
// menu behind the button.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectFits } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import { WebsiteTopBar } from './top-bars';

/** The full menu in the order of the server (K1), health videos last. */
const ALL = [
    'nav.website.find_doctor',
    'nav.website.services',
    'nav.website.how_it_works',
    'nav.website.faq',
    'nav.website.for_doctors',
    'nav.website.perks',
    'nav.website.blog',
    'nav.patient.videos',
];
const openMenu = { bn: 'মেনু খুলুন', en: 'Open the menu' };

async function show(
    width: number,
    options: {
        locale: 'bn' | 'en';
        largeText?: boolean;
        lowData?: boolean;
        count?: number;
    },
) {
    const { locale, largeText = false, lowData = false, count = 4 } = options;
    await page.viewport(width, 900);
    await renderKitPage(
        <WebsiteTopBar
            links={ALL.slice(0, count).map((labelKey) => ({
                href: `/${locale}/${labelKey}`,
                labelKey,
            }))}
            homeHref={`/${locale}`}
            signInHref="/app/sign-in"
            bookHref={`/${locale}/doctors`}
            languageHrefs={{ bn: '/bn', en: '/en' }}
        />,
        {
            locale,
            props: {
                prefs: {
                    ...siteProps(locale).prefs,
                    large_text: largeText,
                    low_data: lowData,
                },
            },
        },
    );
    await document.fonts.ready;
}

/** The menu links the bar shows. */
function shownLinks(): HTMLElement[] {
    return [...document.querySelectorAll<HTMLElement>('header nav a')].filter(
        (link) => link.getBoundingClientRect().width > 0,
    );
}

/** How many lines the words of an element take. */
function linesOf(element: HTMLElement): number {
    const range = document.createRange();
    range.selectNodeContents(element);
    const height = range.getBoundingClientRect().height;

    return Math.round(
        height / parseFloat(getComputedStyle(element).lineHeight),
    );
}

/** Every link and button that is seen stands inside the bar and beside its neighbours. */
function expectInsideTheBar() {
    const bar = document.querySelector('header')!.getBoundingClientRect();
    const seen = [
        ...document.querySelectorAll<HTMLElement>('header a, header button'),
    ]
        .map((element) => ({
            name: element.textContent ?? '',
            box: element.getBoundingClientRect(),
        }))
        .filter(({ box }) => box.width > 0)
        .sort((a, b) => a.box.left - b.box.left);

    for (const [index, { name, box }] of seen.entries()) {
        expect(box.top, `"${name}" leaves the bar`).toBeGreaterThanOrEqual(
            bar.top - 0.5,
        );
        expect(box.bottom, `"${name}" leaves the bar`).toBeLessThanOrEqual(
            bar.bottom + 0.5,
        );
        if (index > 0) {
            const before = seen[index - 1]!;
            expect(
                box.left,
                `"${name}" stands on "${before.name}"`,
            ).toBeGreaterThanOrEqual(before.box.right - 0.5);
        }
    }
}

describe.each(['bn', 'en'] as const)('website menu, %s', (locale) => {
    it.each([
        [768, false, 8],
        [1024, false, 8],
        [1279, false, 8],
        [1280, false, 4],
        [1280, false, 8],
        [1440, false, 8],
        [768, true, 8],
        [1280, true, 8],
        [1440, true, 8],
        [1663, true, 8],
        [1664, true, 8],
        [1920, true, 8],
    ])(
        'stays in its bar at %i px, large text %s, %i links',
        async (width, largeText, count) => {
            await show(width, { locale, largeText, count });

            expectFits(width);
            expectInsideTheBar();
        },
    );

    it('shows the words from 1280 px on, and the menu button at every width', async () => {
        const button = { name: openMenu[locale] };

        await show(1280, { locale });
        const bar = within(screen.getByRole('banner'));
        expect(bar.getByRole('navigation')).toBeVisible();
        expect(bar.getByRole('button', button)).toBeVisible();

        await page.viewport(1200, 900);
        await expect.poll(() => bar.queryByRole('navigation')).toBeNull();
        expect(bar.getByRole('button', button)).toBeVisible();
    });

    it.each([
        [1279, false, false, 0],
        [1280, false, false, 4],
        [1280, false, true, 4],
        [1440, false, false, 5],
        [1440, false, true, 5],
        [1440, true, false, 0],
        [1664, true, false, 4],
        [1920, true, false, 5],
    ])(
        'at %i px, large text %s, low data %s: the first %i of eight links, each on one line',
        async (width, largeText, lowData, count) => {
            await show(width, { locale, largeText, lowData, count: 8 });

            const shown = shownLinks();
            expect(shown.map((link) => link.getAttribute('href'))).toEqual(
                ALL.slice(0, count).map((key) => `/${locale}/${key}`),
            );
            expect(shown.map(linesOf)).toEqual(shown.map(() => 1));
            expectInsideTheBar();
        },
    );

    it('changes to the menu button at 1280 px when the text is 130 %', async () => {
        await show(1280, { locale, largeText: true });
        const bar = within(screen.getByRole('banner'));

        expect(bar.queryByRole('navigation')).not.toBeInTheDocument();
        expect(
            bar.getByRole('button', { name: openMenu[locale] }),
        ).toBeVisible();
    });
});
