// The title of the tab stays in the browser history of a phone that a family shares, and of a clinic
// computer (privacy review of 24 Dec, M3). So on every vault page it is one fixed word for the kind
// of page: never the title of a paper, a person's name or a doctor's name, in any state. This file
// finds the pages by itself: a page is checked from the day its file is there.
import type { ComponentType, ReactNode } from 'react';
import { cleanup } from '@testing-library/react';
import { beforeAll, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from './render';
import { titleProblems, vaultPageStates } from './vault-pages';

const shown = vi.hoisted(() => ({ title: '' }));

vi.mock('@inertiajs/react', async (importOriginal) => {
    const call = () => vi.fn();

    return {
        ...(await importOriginal<typeof import('@inertiajs/react')>()),
        Head: ({ title }: { title?: string; children?: ReactNode }) => {
            shown.title = title ?? '';

            return null;
        },
        usePage: () => ({
            url: '/app/people/p1/vault',
            props: { errors: {}, auth: { user: null, permissions: [] } },
        }),
        router: {
            get: call(),
            post: call(),
            visit: call(),
            reload: call(),
            on: () => () => undefined,
        },
    };
});

type PageModule = { default: ComponentType<Record<string, unknown>> };

const files = import.meta.glob<PageModule>([
    '/resources/js/pages/patient/vault/*.tsx',
    '/resources/js/pages/console/shared-records/*.tsx',
    '!**/*.test.tsx',
]);

/** The pages of the contract whose file is there. */
const built = Object.entries(vaultPageStates).flatMap(([page, states]) => {
    const file = `/resources/js/pages/${page}.tsx`;

    return file in files ? [{ page, states, load: files[file] }] : [];
});

describe('the document title of the vault pages', () => {
    const pages = new Map<string, PageModule['default']>();

    // The first import of a page takes seconds on a busy PC. That is no part of what is tested, so
    // it does not count against the limit of a test.
    beforeAll(async () => {
        await Promise.all(
            built.map(async ({ page, load }) => {
                pages.set(page, (await load()).default);
            }),
        );
    }, 60_000);

    it('is looked at for every page of the contract that is built', () => {
        const known = Object.keys(vaultPageStates).map(
            (page) => `/resources/js/pages/${page}.tsx`,
        );

        expect(built.length).toBe(
            Object.keys(files).filter((file) => known.includes(file)).length,
        );
    });

    for (const { page, states } of built) {
        it(`is one fixed word on ${page}`, () => {
            const PageComponent = pages.get(page)!;
            const seen = [];

            for (const [state, example] of Object.entries(states)) {
                if (example.props === null) {
                    continue;
                }

                shown.title = '';
                renderKit(<PageComponent {...example.props} />);
                seen.push({ state, props: example.props, title: shown.title });
                cleanup();
            }

            expect(titleProblems(seen)).toEqual([]);
        });
    }
});
