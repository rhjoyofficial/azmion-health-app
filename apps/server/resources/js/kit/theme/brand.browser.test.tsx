// R16 / CR-12 (verifier round 1, MEDIUM 1): the alternative brand end to end in a real browser. The
// CSS variables are the server's own (fixture checked by UiKitBrandFixtureTest against the
// /dev/ui-kit?brand=alt response); the brand provider writes them, the real CSS paints them.
// Light takes the brand, Night keeps the design (the brand is Light only), both pass axe with the
// contrast rule on, and both leave a screenshot as evidence.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import UiKit from '@/pages/dev/ui-kit';
import { renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import altBrand from '@/kit/test/fixtures/alt-brand-css-vars.json';

const switches = {
    lang: null,
    theme: null,
    digits: null,
    large: null,
    low: null,
    brand: 'alt',
};

function rgb(hex: string): string {
    const [r, g, b] = [1, 3, 5].map((at) =>
        parseInt(hex.slice(at, at + 2), 16),
    );

    return `rgb(${r}, ${g}, ${b})`;
}

describe('alternative brand (purple primary), end to end', () => {
    it.each(['light', 'dark'] as const)('%s', async (theme) => {
        // Tall enough that the whole Basics section is painted for the screenshot.
        await page.viewport(1280, 2600);
        await renderKitPage(<UiKit switches={switches} />, {
            theme,
            locale: 'en',
            url: '/dev/ui-kit?brand=alt',
            cssVars: altBrand,
            props: { switches },
        });

        const primary = screen.getAllByRole('button', { name: 'primary' })[0]!;
        // Night: the design's primary/400 (#34B5A9, tokens.css), never the brand's.
        const expected =
            theme === 'light'
                ? rgb(altBrand['--dorodi-primary-600'])
                : rgb('#34B5A9');
        expect(rgb(altBrand['--dorodi-primary-400'])).not.toBe(rgb('#34B5A9'));

        await expect
            .poll(() => getComputedStyle(primary).backgroundColor)
            .toBe(expected);

        await expectNoAxeViolationsAll();

        // The Basics section (buttons, chips, badges): the whole gallery is too tall to paint.
        const basics = document.querySelector(
            'section[aria-labelledby="basics"]',
        )!;
        const shot: string | { base64: string } = await page
            .elementLocator(basics)
            .screenshot({ base64: true, save: false });
        const png = typeof shot === 'string' ? shot : shot.base64;
        await kitCommands.writeEvidence(
            `brand-alt-${theme === 'light' ? 'light' : 'night'}.png`,
            png,
            'base64',
        );
    });
});
