// Setup of `pnpm test:browser` (headless Chromium, plan-WP-06 R16). Unlike the jsdom setup there are
// no browser stubs: real layout, real CSS (app.css with the tokens and fonts), real matchMedia.
// - jest-dom matchers through `expect.extend` (as in setup.ts).
// - the same Inertia mock: `usePage()` returns the page a test sets, `router` calls are recorded.
// - the <style id="brand-theme"> element the Blade view renders, so the brand provider can write it.
// - no animations or transitions: axe measures colours at rest, screenshots are stable.
// - `expectNoAxeViolationsAll`: axe-core with EVERY rule on, the contrast rule included.
import '../../../css/app.css';
import * as matchers from '@testing-library/jest-dom/matchers';
import { cleanup } from '@testing-library/react';
import axe from 'axe-core';
import type { Page, PageProps } from '@inertiajs/core';
import { afterEach, expect, vi } from 'vite-plus/test';
import { commands } from 'vite-plus/test/browser/context';
import { syncAppearance } from '@/hooks/use-appearance';

expect.extend(matchers);

{
    const brand = document.createElement('style');
    brand.id = 'brand-theme';
    document.head.append(brand);

    const still = document.createElement('style');
    still.dataset.noMotion = '';
    still.textContent =
        '*, *::before, *::after { animation-duration: 0s !important; animation-delay: 0s !important; transition-duration: 0s !important; transition-delay: 0s !important; }';
    document.head.append(still);
}

// Resource timing. The dev server sends every module as its own file, so a test page fills
// Chromium's default buffer of 250 entries before it renders anything, and every later request (the
// sign-in photo, the fonts) is then silently not recorded. Tests that count requests read this
// buffer (auth photo panel, page weight), so it is made large, and a full buffer fails the run
// loudly instead of hiding requests.
performance.setResourceTimingBufferSize(10_000);
performance.addEventListener('resourcetimingbufferfull', () => {
    throw new Error(
        'Resource timing buffer full (10,000 entries): raise it in kit/test/browser-setup.ts',
    );
});

type TestPage = Page<PageProps>;

function blankPage(): TestPage {
    return {
        component: 'test',
        props: { errors: {} },
        url: '/test',
        version: null,
        clearHistory: false,
        encryptHistory: false,
        rememberedState: {},
    } as unknown as TestPage;
}

// On globalThis: in browser mode the setup file and a test's import of it are two module
// instances, so a module variable would not be shared.
const shared = globalThis as typeof globalThis & { kitTestPage?: TestPage };
shared.kitTestPage = blankPage();

/** Props the next `usePage()` call returns (merged over an empty page). */
export function setPageProps(
    props: Record<string, unknown>,
    url = '/test',
    component = 'test',
) {
    shared.kitTestPage = {
        ...blankPage(),
        component,
        url,
        props: { errors: {}, ...props },
    } as TestPage;
}

vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();

    return {
        ...original,
        Head: () => null,
        usePage: () => shared.kitTestPage,
        router: {
            get: vi.fn(),
            post: vi.fn(),
            visit: vi.fn(),
            reload: vi.fn(),
            clearHistory: vi.fn(),
            on: vi.fn(() => () => undefined),
        },
    };
});

afterEach(() => {
    cleanup();
    shared.kitTestPage = blankPage();
    window.localStorage.clear();
    // Through the theme hook: it remembers the mode, so a bare class change would go unseen.
    syncAppearance('light');
    document.documentElement.classList.remove('large-text');
    document.getElementById('brand-theme')!.textContent = '';
});

type Weight = { files: number; raw: number; gzip: number };

/**
 * The Node-side commands of vite.config.ts (browser-commands.ts), typed here: Vitest's own
 * BrowserCommands interface sits in a module pnpm keeps out of reach for augmentation.
 */
export const kitCommands = commands as unknown as {
    writeEvidence: (
        name: string,
        content: string,
        encoding: 'base64' | 'utf8',
        folder?: 'wp-06' | 'wp-07' | 'wp-09' | 'wp-10' | 'wp-18' | 'wp-23',
    ) => Promise<string>;
    pageWeight: (
        page: string,
        locale: 'bn' | 'en',
        fonts: string[],
        wordsOf?: string,
    ) => Promise<{
        locale: string;
        words: string[];
        js: Weight;
        start: Weight & { names: string[]; holds: string[] };
        css: Weight;
        fonts: Weight & { names: string[] };
        total: { raw: number; transfer: number };
    }>;
    reduceMotion: (isOn: boolean) => Promise<void>;
};

/** Fails with every violation (node, rule, and for contrast the measured ratio) axe-core finds. */
export async function expectNoAxeViolationsAll(
    node: Element = document.body,
): Promise<void> {
    const result = await axe.run(node, { resultTypes: ['violations'] });

    if (result.violations.length > 0) {
        const lines = result.violations.flatMap((violation) =>
            violation.nodes.map(
                (n) =>
                    `${violation.id}: ${n.target.join(' ')} ${n.any[0]?.message ?? violation.help}\n    ${n.html.slice(0, 300)}`,
            ),
        );

        throw new Error(`axe-core violations:\n${lines.join('\n')}`);
    }
}
