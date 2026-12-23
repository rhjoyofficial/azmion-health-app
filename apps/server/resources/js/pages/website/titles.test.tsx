// The title of the browser tab on the pages of the website, and the error page's words for each status the
// server renders it with (plan-WP-10, lead decision K7).
import { screen } from '@testing-library/react';
import type { ComponentType } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { messagesFor, renderKit } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteDoctorFixtures } from '@/kit/test/site-fixtures-doctors';
import {
    siteVideoProps,
    siteVideosProps,
} from '@/kit/test/site-fixtures-videos';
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

const modules = import.meta.glob<{ default: ComponentType }>(
    ['./*.tsx', '!./*.test.tsx', '!./freeze.tsx', '!./holding.tsx'],
    { eager: true },
);

/** The props of a page: the server names the tab with `seo.title` (plan-WP-10 decision 11). */
function propsOf(file: string): Record<string, unknown> {
    const name = file.replace(/^\.\/(.*)\.tsx$/, '$1');
    const content: Record<string, Record<string, unknown>> = siteContentProps(
        'bn',
    );

    const videos: Record<string, Record<string, unknown>> = {
        videos: siteVideosProps('bn'),
        video: siteVideoProps('bn'),
    };

    // A page of the accounts in the frame of the website: the link of an old number.
    const accounts: Record<string, Record<string, unknown>> = {
        'number-move-object': {
            state: 'confirm',
            returns: false,
            actions: { confirm: '/phone-move/object/abc', home: '/' },
        },
    };

    return (
        content[name] ??
        siteDoctorFixtures[name] ??
        videos[name] ??
        accounts[name] ??
        {}
    );
}

it.each(Object.keys(modules))('%s names the tab', (file) => {
    titles.length = 0;
    const { default: Page } = modules[file]!;
    const props = propsOf(file);
    renderKit(<Page {...props} />, { locale: 'bn' });

    const heading = screen.getByRole('heading', { level: 1 }).textContent;
    const { title } = (props.seo ?? { title: heading }) as { title: string };
    expect(heading).not.toBe('');
    expect(title).not.toBe('');
    expect(titles).toContain(title);
});

describe.each(['bn', 'en'] as const)('the error page, %s', (locale) => {
    it.each([404, 429, 500, 503] as const)(
        'status %i shows the words of its own status',
        (status) => {
            renderKit(
                <SiteError
                    {...siteContentProps(locale).error}
                    status={status}
                />,
                { locale },
            );

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                messagesFor(locale)[`feedback.error_page.${status}.title`]!,
            );
        },
    );
});
