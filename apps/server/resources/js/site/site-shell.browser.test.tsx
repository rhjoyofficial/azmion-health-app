// The website's frame in a real browser (plan-WP-10 decisions 6, 34, 38): axe with contrast in Light and
// Night, bn and en; 360 px with 130 % text, the phone menu open too; the menu at the narrow desktop
// widths; the switches from the keyboard, with the cookie the browser really keeps.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { SiteShell } from './site-shell';

// A site page never gets the work-area props.
const props = { sidebar: undefined };
const words = {
    bn: {
        open: 'মেনু খুলুন',
        menu: 'মেনু',
        large: 'বড় লেখা',
        book: 'ডাক্তার বুক করুন',
        signIn: 'সাইন ইন',
        other: 'English',
    },
    en: {
        open: 'Open the menu',
        menu: 'Menu',
        large: 'Large text',
        book: 'Book a doctor',
        signIn: 'Sign in',
        other: 'বাংলা',
    },
};

/** The menu at its full size (plan-WP-10 decision 19): eight links, health videos last. */
const fullMenu = [
    'nav.website.find_doctor',
    'nav.website.services',
    'nav.website.how_it_works',
    'nav.website.faq',
    'nav.website.for_doctors',
    'nav.website.perks',
    'nav.website.blog',
    'nav.patient.videos',
].map((labelKey) => ({ href: `/x/${labelKey}`, labelKey }));

/** The click is seen, the test page stays. */
const stay = (event: Event) => event.preventDefault();

beforeEach(() => {
    vi.clearAllMocks();
    document.addEventListener('click', stay);
});

afterEach(() => {
    document.removeEventListener('click', stay);
    for (const name of ['locale', 'dorodi_large_text']) {
        document.cookie = `${name}=; path=/; max-age=0`;
    }
});

function shell() {
    return (
        <SiteShell
            frame={{
                menu: fullMenu,
                languageHrefs: { bn: '/bn/faq', en: '/en/faq' },
            }}
        >
            <h1 className="px-4 text-title text-text-primary">Page</h1>
        </SiteShell>
    );
}

/** Every control that is seen and smaller than a finger, 44 px (plan-WP-10 decision 38). */
function smallControls(root: ParentNode): string[] {
    return [...root.querySelectorAll<HTMLElement>('a, button')]
        .map((element) => ({
            name: element.textContent ?? '',
            box: element.getBoundingClientRect(),
        }))
        .filter(({ box }) => box.width > 1 && box.height > 1)
        .filter(({ box }) => box.height < 43.9)
        .map(({ name, box }) => `${name} ${Math.round(box.height)}`);
}

/** No two neighbours of the top bar stand on each other, and no menu word breaks its line box. */
function expectNoOverlap() {
    const items = [
        ...document.querySelectorAll<HTMLElement>(
            'header a, header button, header img',
        ),
    ].filter(
        (element) =>
            element.getBoundingClientRect().width > 0 &&
            element.querySelector('img') === null,
    );
    const boxes = items
        .map((element) => ({
            name: element.textContent ?? '',
            box: element.getBoundingClientRect(),
        }))
        .sort((a, b) => a.box.left - b.box.left);

    for (let index = 1; index < boxes.length; index++) {
        const before = boxes[index - 1]!;
        const after = boxes[index]!;
        if (before.name === '' || after.name === '') {
            continue;
        }
        expect(
            after.box.left,
            `"${after.name}" stands on "${before.name}"`,
        ).toBeGreaterThanOrEqual(before.box.right - 0.5);
    }
    const bar = document.querySelector('header > div')!.getBoundingClientRect();
    for (const { name, box } of boxes) {
        expect(box.bottom, `"${name}" leaves the bar`).toBeLessThanOrEqual(
            bar.bottom + 0.5,
        );
        expect(box.top, `"${name}" leaves the bar`).toBeGreaterThanOrEqual(
            bar.top - 0.5,
        );
    }
}

describe.each(combinations)('SiteShell: $theme, $locale', (combo) => {
    it('passes axe with contrast at 1280 px', async () => {
        await page.viewport(1280, 900);
        await renderKitPage(shell(), { ...combo, props });

        await expectNoAxeViolationsAll();
    });

    it('fits 360 px with 130 % text, the phone menu open too', async () => {
        const { open, menu, large } = words[combo.locale];
        await page.viewport(360, 900);
        await renderKitPage(shell(), { ...combo, largeText: true, props });

        expectFits(360);
        await expectNoAxeViolationsAll();

        await userEvent.click(screen.getByRole('button', { name: open }));
        const sheet = await screen.findByRole('dialog', { name: menu });
        const inMenu = within(sheet).getByRole('button', { name: large });
        expect(inMenu).toHaveAttribute('aria-pressed', 'true');
        expect(inMenu.getBoundingClientRect().height).toBeGreaterThan(43.9);
        expectFits(360);
        await expectNoAxeViolationsAll();
    });
});

describe.each(['bn', 'en'] as const)('the open phone menu, %s', (locale) => {
    it.each([
        [640, false],
        [560, false],
        [640, true],
        [560, true],
    ])(
        'at 360x%i, large text %s: every line can be reached',
        async (height, largeText) => {
            const { open, book, signIn, large } = words[locale];
            await page.viewport(360, height);
            await renderKitPage(shell(), { locale, largeText, props });
            await userEvent.click(screen.getByRole('button', { name: open }));
            const sheet = await screen.findByRole('dialog');

            expect(sheet.getBoundingClientRect().bottom).toBeLessThanOrEqual(
                height,
            );
            for (const control of [
                within(sheet).getByRole('link', { name: book }),
                within(sheet).getByRole('link', { name: signIn }),
                within(sheet).getByRole('button', { name: large }),
            ]) {
                control.scrollIntoView({ block: 'nearest' });
                const box = control.getBoundingClientRect();
                expect(box.bottom).toBeLessThanOrEqual(height);
                // What stands at its middle is the control itself: nothing lies over it.
                expect(
                    control.contains(
                        document.elementFromPoint(
                            box.left + box.width / 2,
                            box.top + box.height / 2,
                        ),
                    ),
                ).toBe(true);
            }
            expectFits(360);
        },
    );

    it('every control is 44 px, the close button too', async () => {
        await page.viewport(360, 900);
        await renderKitPage(shell(), { locale, props });
        await userEvent.click(
            screen.getByRole('button', { name: words[locale].open }),
        );
        const sheet = await screen.findByRole('dialog');
        const close = within(sheet).getAllByRole('button').at(-1)!;

        expect(smallControls(sheet)).toEqual([]);
        expect(close.getBoundingClientRect().width).toBeGreaterThan(43.9);
    });
});

describe.each(['bn', 'en'] as const)('the frame, %s', (locale) => {
    it.each([360, 768, 1280])(
        'every control of the bar is 44 px at %i px',
        async (width) => {
            await page.viewport(width, 900);
            await renderKitPage(shell(), { locale, props });

            expect(smallControls(screen.getByRole('banner'))).toEqual([]);
        },
    );

    it.each([360, 768, 1280])(
        'every control of the footer is 44 px at %i px, for a mouse too',
        async (width) => {
            await page.viewport(width, 900);
            await renderKitPage(shell(), { locale, props });
            const footer = screen.getByRole('contentinfo');

            expect(smallControls(footer)).toEqual([]);
            // Decision 38 holds at every width; a short word is not a narrow target either.
            for (const link of footer.querySelectorAll('nav a')) {
                expect(link.getBoundingClientRect().width).toBeGreaterThan(
                    43.9,
                );
            }
        },
    );

    it('the footer has no folds after a change to a wide window', async () => {
        await page.viewport(360, 900);
        await renderKitPage(shell(), { locale, props });
        const footer = screen.getByRole('contentinfo');
        expect(footer.querySelectorAll('details').length).toBeGreaterThan(0);

        await page.viewport(1280, 900);
        // A fold is a group too, until the footer has seen the new width.
        await within(footer).findByRole('group');
        expect(footer.querySelectorAll('details')).toHaveLength(0);
        expect(smallControls(footer)).toEqual([]);
    });

    it.each([
        [360, false, false],
        [360, true, false],
        [767, false, false],
        [768, false, true],
        [768, true, true],
        [1440, true, true],
    ])(
        'at %i px, large text %s: language and menu stay; Sign in and Book: %s',
        async (width, largeText, both) => {
            const { open, menu, other, signIn, book } = words[locale];
            await page.viewport(width, 900);
            await renderKitPage(shell(), { locale, largeText, props });
            const bar = within(screen.getByRole('banner'));

            expect(bar.getByRole('link', { name: other })).toBeVisible();
            expect(bar.getByRole('button', { name: open })).toBeVisible();
            expect(bar.getByText(menu)).toBeVisible();
            for (const name of [signIn, book]) {
                expect(bar.queryAllByRole('link', { name })).toHaveLength(
                    both ? 1 : 0,
                );
            }
            expectFits(width);
            expectNoOverlap();
        },
    );
});

it('Bangla uses three weights of its font, not four: captions stand at 400', async () => {
    await page.viewport(360, 900);
    await renderKitPage(shell(), { locale: 'bn', props });
    await userEvent.click(screen.getByRole('button', { name: words.bn.open }));
    await screen.findByRole('dialog');

    const medium = [...document.querySelectorAll<HTMLElement>('body *')].filter(
        (element) =>
            element.textContent !== '' &&
            getComputedStyle(element).fontWeight === '500',
    );
    expect(medium.map((element) => element.textContent)).toEqual([]);
});

describe.each(['bn', 'en'] as const)('the top menu, %s', (locale) => {
    it.each([768, 1024, 1280])('keeps its place at %i px', async (width) => {
        await page.viewport(width, 900);
        await renderKitPage(shell(), { locale, props });

        expectFits(width);
        expectNoOverlap();
    });
});

describe('from the keyboard', () => {
    it('Enter on the language link keeps the choice in the locale cookie', async () => {
        await page.viewport(1280, 900);
        await renderKitPage(shell(), { props });
        const link = within(screen.getByRole('banner')).getByRole('link', {
            name: 'বাংলা',
        });

        // From the top of the page: one that follows another page has the focus on its heading (lib/heading-focus.ts).
        document.body.tabIndex = -1;
        document.body.focus();
        document.body.removeAttribute('tabindex');
        for (let press = 0; press < 15; press++) {
            await userEvent.keyboard('{Tab}');
            if (document.activeElement === link) {
                break;
            }
        }
        expect(link).toHaveFocus();
        expect(document.cookie).not.toContain('locale=');
        await userEvent.keyboard('{Enter}');

        expect(document.cookie.split('; ')).toContain('locale=bn');
    });

    it('Space on the large-text switch of the footer keeps it and reloads the props', async () => {
        await page.viewport(1280, 900);
        await renderKitPage(shell(), { props });
        const button = within(screen.getByRole('contentinfo')).getByRole(
            'button',
            { name: 'Large text' },
        );

        button.focus();
        await userEvent.keyboard(' ');

        expect(document.cookie.split('; ')).toContain('dorodi_large_text=1');
        expect(vi.mocked(router).reload.mock.calls).toHaveLength(1);
    });
});
