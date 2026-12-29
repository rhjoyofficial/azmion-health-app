// Test setup for `vp test` (jsdom). Loaded by the `test.setupFiles` entry of vite.config.ts.
// - jest-dom matchers through `expect.extend`: the package's /vitest entry imports the bare
//   `vitest` package, which pnpm does not expose next to vite-plus (plan-WP-06 decision 30).
// - an axe-core helper with the colour-contrast rule off (jsdom has no layout; contrast is
//   proven by the token test and by axe in the real browser, decision 32).
// - an Inertia mock: `router` calls are recorded, `usePage()` returns a page the test sets,
//   `<Head>` renders nothing (it needs the app's head manager).
// - browser APIs jsdom lacks: ResizeObserver (Radix, input-otp, floating-ui measure with it) and
//   matchMedia (a wide screen: max-width queries do not match; a test may replace it).
import * as matchers from '@testing-library/jest-dom/matchers';
import { cleanup } from '@testing-library/react';
import axe from 'axe-core';
import type { Page, PageProps } from '@inertiajs/core';
import { afterEach, expect, vi } from 'vite-plus/test';

expect.extend(matchers);

class ResizeObserverStub {
    observe() {}
    unobserve() {}
    disconnect() {}
}

window.ResizeObserver ??=
    ResizeObserverStub as unknown as typeof ResizeObserver;

// Always replaced: jsdom's own answers false to every query (a phone narrower than 0 px).
{
    window.matchMedia = ((query: string) => ({
        matches: !query.includes('max-width'),
        media: query,
        onchange: null,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
        dispatchEvent: () => false,
    })) as unknown as typeof window.matchMedia;
}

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

let currentPage: TestPage = blankPage();

/** Props the next `usePage()` call returns (merged over an empty page). */
export function setPageProps(props: Record<string, unknown>, url = '/test') {
    currentPage = {
        ...blankPage(),
        url,
        props: { errors: {}, ...props },
    } as TestPage;
}

/** The page `usePage()` gives, for a test file that mocks Inertia in its own way. */
export function currentTestPage(): TestPage {
    return currentPage;
}

vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();

    return {
        ...original,
        Head: () => null,
        usePage: () => currentPage,
        // Only the calls the kit makes; a component calling anything else fails loudly.
        router: {
            get: vi.fn(),
            post: vi.fn(),
            visit: vi.fn(),
            replace: vi.fn(),
            reload: vi.fn(),
            clearHistory: vi.fn(),
            on: vi.fn(() => () => undefined),
        },
    };
});

afterEach(() => {
    cleanup();
    currentPage = blankPage();
    window.localStorage.clear();
    document.cookie
        .split(';')
        .map((part) => part.split('=')[0]?.trim())
        .filter((name): name is string => Boolean(name))
        .forEach((name) => {
            document.cookie = `${name}=; max-age=0; path=/`;
        });
});

/** Fails with the violation ids when axe-core finds anything (contrast rule off in jsdom). */
export async function expectNoAxeViolations(
    node: Element = document.body,
): Promise<void> {
    const result = await axe.run(node, {
        rules: { 'color-contrast': { enabled: false } },
    });

    if (result.violations.length > 0) {
        const lines = result.violations.map(
            (violation) =>
                `${violation.id}: ${violation.help} (${violation.nodes
                    .map((n) => n.target.join(' '))
                    .join(', ')})`,
        );

        throw new Error(`axe-core violations:\n${lines.join('\n')}`);
    }
}
