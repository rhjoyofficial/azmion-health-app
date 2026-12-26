// Walk of 26 Dec, L6: with the text at 200 percent on a phone of 360 px the days of the list and the
// buttons over a picture pushed the page wide. Nothing scrolls sideways (WCAG 1.4.4 and 1.4.10).
import { screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { setPageProps } from '@/kit/test/browser-setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import VaultIndex from './index';
import VaultItem from './item';

const states = {
    list: () => (
        <VaultIndex {...vaultPageStates['patient/vault/index'].full.props} />
    ),
    paper: () => (
        <VaultItem {...vaultPageStates['patient/vault/item'].full.props} />
    ),
} satisfies Record<string, () => ReactElement>;

beforeEach(async () => {
    await page.viewport(360, 740);
    document.documentElement.style.fontSize = '200%';
});

afterEach(() => {
    document.documentElement.style.fontSize = '';
});

/** What stands out over the right edge of the window, by its words. */
const tooWide = () =>
    [...document.querySelectorAll('main *')]
        .filter(
            (one) =>
                one.getBoundingClientRect().right > window.innerWidth + 1 &&
                one.closest('.overflow-auto, .sr-only') === null,
        )
        .map((one) => one.textContent || one.tagName);

it.each(['list', 'paper'] as const)(
    'fits on a narrow phone with large text: the %s',
    async (name) => {
        setPageProps({});
        await renderKitPage(states[name](), { locale: 'en', theme: 'light' });

        expect(screen.getByRole('heading', { level: 1 })).toBeVisible();
        expect(tooWide()).toEqual([]);
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(360);
    },
);
