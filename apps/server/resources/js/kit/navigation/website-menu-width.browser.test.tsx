// The website's top menu against the room it has (plan-WP-10 decisions 19 and 34). The menu grows with the
// pages that go live, with the language and with large text, so the bar changes to the menu button
// while the words still fit, not at the width of a phone.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectFits } from '@/kit/test/browser-shots';
import { WebsiteTopBar } from './top-bars';

const ALL = [
    'find_doctor',
    'how_it_works',
    'services',
    'faq',
    'blog',
    'perks',
    'for_doctors',
];
const openMenu = { bn: 'মেনু খুলুন', en: 'Open the menu' };

async function show(
    width: number,
    options: { locale: 'bn' | 'en'; largeText?: boolean; count?: number },
) {
    const { locale, largeText = false, count = 4 } = options;
    await page.viewport(width, 900);
    await renderKitPage(
        <WebsiteTopBar
            links={ALL.slice(0, count).map((name) => ({
                href: `/${locale}/${name}`,
                labelKey: `nav.website.${name}`,
            }))}
            homeHref={`/${locale}`}
            signInHref="/app/sign-in"
            bookHref={`/${locale}/doctors`}
            languageHrefs={{ bn: '/bn', en: '/en' }}
        />,
        { locale, largeText },
    );
    await document.fonts.ready;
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
        [768, false, 7],
        [1024, false, 7],
        [1279, false, 7],
        [1280, false, 4],
        [1280, false, 7],
        [1440, false, 7],
        [768, true, 4],
        [1280, true, 7],
        [1440, true, 7],
        [1663, true, 7],
        [1664, true, 7],
        [1920, true, 7],
    ])(
        'stays in its bar at %i px, large text %s, %i links',
        async (width, largeText, count) => {
            await show(width, { locale, largeText, count });

            expectFits(width);
            expectInsideTheBar();
        },
    );

    it('shows the words from 1280 px on, and the menu button below', async () => {
        const button = { name: openMenu[locale] };

        await show(1280, { locale });
        const bar = within(screen.getByRole('banner'));
        expect(bar.getByRole('navigation')).toBeVisible();
        expect(bar.queryByRole('button', button)).not.toBeInTheDocument();

        await page.viewport(1200, 900);
        await expect.poll(() => bar.queryByRole('navigation')).toBeNull();
        expect(bar.getByRole('button', button)).toBeVisible();
    });

    it('changes to the menu button at 1280 px when the text is 130 %', async () => {
        await show(1280, { locale, largeText: true });
        const bar = within(screen.getByRole('banner'));

        expect(bar.queryByRole('navigation')).not.toBeInTheDocument();
        expect(
            bar.getByRole('button', { name: openMenu[locale] }),
        ).toBeVisible();
    });
});
