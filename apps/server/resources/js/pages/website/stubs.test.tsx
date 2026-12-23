// Every page name of plan-WP-10 has a page (round 1: the shell and a heading), so that the server's
// tests find their components. E1 and E2 take a name out of STUBS when they build the page.
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { screen } from '@testing-library/react';
import type { ComponentType } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';

const PAGES = [
    'home',
    'services',
    'faq',
    'blog',
    'post',
    'legal-index',
    'legal-page',
    'legal-consent',
    'cms-page',
    'doctors',
    'doctor',
    'error',
];
const BUILT = ['doctors', 'doctor'];
const STUBS = PAGES.filter((name) => !BUILT.includes(name));

// Eager: loading the kit for the first page must not count as the time of a test.
const modules = import.meta.glob<{ default: ComponentType }>(
    ['./*.tsx', '!./*.test.tsx'],
    { eager: true },
);

it.each(PAGES)('%s has a page file', (name) => {
    expect(existsSync(resolve(`resources/js/pages/website/${name}.tsx`))).toBe(
        true,
    );
});

describe.each(['bn', 'en'] as const)('stub, %s', (locale) => {
    it.each(STUBS)(
        '%s: the shell and one h1, with only the props of the website',
        async (name) => {
            const { default: Page } = modules[`./${name}.tsx`]!;
            setPageProps(siteProps(locale), `/${locale}`);
            const { container } = renderKit(<Page />, { locale });

            const headings = screen.getAllByRole('heading', { level: 1 });
            expect(headings).toHaveLength(1);
            // A word of the word files, not a bare key.
            expect(headings[0]!.textContent).not.toMatch(/^[a-z_]+\./);
            expect(screen.getByRole('main')).toContainElement(headings[0]!);
            expect(screen.getByRole('contentinfo')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        },
    );
});
