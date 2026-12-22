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
    bn: { open: 'মেনু খুলুন', menu: 'মেনু', large: 'বড় লেখা' },
    en: { open: 'Open the menu', menu: 'Menu', large: 'Large text' },
};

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
        <SiteShell frame={{ languageHrefs: { bn: '/bn/faq', en: '/en/faq' } }}>
            <h1 className="px-4 text-title text-text-primary">Page</h1>
        </SiteShell>
    );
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
