// The content pages of the website in a real browser (plan-WP-10 decisions 23 and 38): axe with contrast in Light
// and Night, bn and en; no sideways scroll from 360 px with 130 % text up to a wide screen; every control
// as large as a finger; and the print of a legal text.
import type { ComponentType } from 'react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { cdp, page } from 'vite-plus/test/browser/context';
import type { Theme } from '@/kit/test/browser-pages';
import {
    combinations,
    renderKitPage,
    siteContentProps,
} from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import Blog from './blog';
import CmsPage from './cms-page';
import SiteError from './error';
import Faq from './faq';
import Home from './home';
import LegalConsent from './legal-consent';
import LegalIndex from './legal-index';
import LegalPage from './legal-page';
import Post from './post';
import Services from './services';

const PAGES = {
    home: Home,
    services: Services,
    faq: Faq,
    blog: Blog,
    post: Post,
    'legal-index': LegalIndex,
    'legal-page': LegalPage,
    'legal-consent': LegalConsent,
    'cms-page': CmsPage,
    error: SiteError,
} as Record<string, ComponentType<object>>;

// The props the website really gets: no work-area props, Latin digits (SharedUiProps::forSite).
const propsFor = (
    locale: Locale,
    theme: Theme = 'light',
    largeText = false,
) => {
    const shared = siteProps(locale);

    return {
        sidebar: undefined,
        prefs: { ...shared.prefs, theme, large_text: largeText },
    };
};

function view(name: string, locale: Locale) {
    const Page = PAGES[name]!;
    const fixtures: Record<string, object> = siteContentProps(locale);

    return <Page {...fixtures[name]} />;
}

/** The controls of the page itself that are smaller than a finger; a link inside a line of text may be. */
const smallControls = () =>
    [...document.querySelectorAll<HTMLElement>('main a, main button')]
        .filter((element) => {
            const after = getComputedStyle(element, '::after');

            // A card is pressed anywhere: the link in its title covers it.
            return after.content === 'none' || after.position !== 'absolute';
        })
        .filter((element) => element.getBoundingClientRect().height < 43.9)
        .map((element) => element.textContent);

type Session = {
    send: (method: string, params?: object) => Promise<unknown>;
};
const media = (value: '' | 'print') =>
    (cdp() as unknown as Session).send('Emulation.setEmulatedMedia', {
        media: value,
    });

afterEach(() => media(''));

describe.each(Object.keys(PAGES))('%s', (name) => {
    it.each(combinations)(
        'passes axe with contrast: $theme, $locale',
        async (combo) => {
            await page.viewport(1280, 900);
            await renderKitPage(view(name, combo.locale), {
                ...combo,
                props: propsFor(combo.locale, combo.theme),
            });

            await expectNoAxeViolationsAll();
        },
    );

    it.each([
        [320, false],
        [320, true],
        [360, true],
        [390, false],
        [390, true],
        [768, true],
        [1024, true],
        [1440, false],
    ])('fits %i px, large text %s', async (width, largeText) => {
        await page.viewport(width, 900);
        await renderKitPage(view(name, 'bn'), {
            locale: 'bn',
            props: propsFor('bn', 'light', largeText),
        });

        expectFits(width);
        expect(smallControls()).toEqual([]);
    });
});

it.each([
    [390, 'Dorodi'],
    [
        768,
        'A long name of a brand that needs its own line, longer than the column of a post',
    ],
])(
    'a post at %i px: "Copy link" starts where the text above it starts',
    async (width, name) => {
        await page.viewport(width, 900);
        await renderKitPage(view('post', 'en'), {
            props: {
                ...propsFor('en'),
                brand: { ...siteProps('en').brand, name },
            },
        });
        const icon = [...document.querySelectorAll('main button svg')][0]!;
        const day = document.querySelector('main header time')!;

        expect(icon.getBoundingClientRect().top).toBeGreaterThan(
            day.getBoundingClientRect().bottom,
        );
        expect(
            Math.abs(
                icon.getBoundingClientRect().left -
                    day.getBoundingClientRect().left,
            ),
        ).toBeLessThan(3);
    },
);

it.each(['post', 'cms-page'])(
    '%s: a picture has its room before it has come, so the text does not jump',
    async (name) => {
        await page.viewport(390, 900);
        // No server answers for the pictures here: none of them ever comes.
        await renderKitPage(view(name, 'en'), { props: propsFor('en') });
        const box = document
            .querySelector('main figure img')!
            .getBoundingClientRect();

        expect(box.width).toBeGreaterThan(300);
        expect(box.width / box.height).toBeCloseTo(1.5, 1);
    },
);

describe('on paper', () => {
    const display = (selector: string) =>
        getComputedStyle(document.querySelector(selector)!).display;

    it.each(['light', 'dark'] as const)(
        'a draft (%s): the text without menu, footer and buttons, the line as the head of every page',
        async (theme) => {
            await page.viewport(800, 1100);
            await renderKitPage(view('legal-page', 'bn'), {
                locale: 'bn',
                theme,
                props: propsFor('bn', theme),
            });
            await media('print');
            await expect.poll(() => matchMedia('print').matches).toBe(true);

            for (const gone of [
                '[data-website] > header',
                '[data-website] > footer',
                'main nav',
                'main button',
            ]) {
                expect(display(gone), gone).toBe('none');
            }
            expect(display('[data-legal-sheet]')).toBe('table');
            expect(display('[data-legal-draft]')).toBe('table-header-group');
            expect(display('[data-legal-text]')).toBe('table-row-group');
            // White paper and dark letters, also from Night.
            const text = document.querySelector('main h1')!;
            expect(getComputedStyle(text).color).toMatch(
                /^rgb\((\d|[1-5]\d), /,
            );
            await expectNoAxeViolationsAll();
        },
    );
});
