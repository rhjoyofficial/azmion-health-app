// The title of the browser tab on the pages of the website, and the error page's words for each status the
// server renders it with (plan-WP-10, lead decision K7).
import { screen } from '@testing-library/react';
import type { ComponentType } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { siteContentFixtures } from '@/kit/test/site-fixtures-content';
import { siteDoctorFixtures } from '@/kit/test/site-fixtures-doctors';
import { siteProps } from '@/kit/test/site-props';
import SiteError from './error';

const titles = vi.hoisted(() => [] as (string | undefined)[]);

// The mock of the setup file, with a Head that tells its title.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();

    return {
        ...original,
        Head: ({ title }: { title?: string }) => {
            titles.push(title);

            return null;
        },
        usePage: () => ({
            component: 'website/test',
            url: '/bn',
            props: siteProps('bn'),
        }),
    };
});

/** A built page needs its props; a stub has none. */
const fixtures = { ...siteContentFixtures, ...siteDoctorFixtures };

const modules = import.meta.glob<{
    default: ComponentType<Record<string, unknown>>;
}>(['./*.tsx', '!./*.test.tsx', '!./freeze.tsx', '!./holding.tsx'], {
    eager: true,
});

it.each(Object.keys(modules))('%s names the tab by its heading', (file) => {
    titles.length = 0;
    const { default: Page } = modules[file]!;
    const name = file.replace(/^\.\/|\.tsx$/g, '');
    renderKit(<Page {...fixtures[name]} />, { locale: 'bn' });

    const heading = screen.getByRole('heading', { level: 1 }).textContent;
    expect(heading).not.toBe('');
    expect(titles).toContain(heading);
});

describe.each(['bn', 'en'] as const)('the error page, %s', (locale) => {
    it.each([404, 429, 500, 503] as const)(
        'status %i shows the words of its own status',
        (status) => {
            renderKit(<SiteError status={status} />, { locale });

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                messagesFor(locale)[`feedback.error_page.${status}.title`]!,
            );
        },
    );
});
