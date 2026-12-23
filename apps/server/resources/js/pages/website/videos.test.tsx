// The public video list (plan-WP-10 decision 24).
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    noVideos,
    sampleVideoId,
    siteVideosProps,
} from '@/kit/test/site-fixtures-videos';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import type { SiteVideosPageProps } from '@/types/site-videos';
import Videos from './videos';

function show(
    changes: Partial<SiteVideosPageProps> = {},
    locale: Locale = 'en',
) {
    setPageProps(siteProps(locale), `/${locale}/videos`);

    return renderKit(<Videos {...siteVideosProps(locale, changes)} />, {
        locale,
    });
}

const main = () => within(screen.getByRole('main'));
const visits = () => vi.mocked(router).get.mock.calls;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    '%s',
    (_name, look) => {
        it.each([
            ['a full list', {}],
            ['no video at all', { ...noVideos, otherLanguageHref: null }],
            [
                'nothing found',
                {
                    videos: [],
                    olderCursor: null,
                    filters: { q: 'zz', topic: null },
                },
            ],
        ])('%s: one h1, axe clean, no bare key', async (_case, changes) => {
            applyTheme(look.theme);
            const { container } = show(changes, look.locale);

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            expect(screen.getByRole('main').textContent).not.toMatch(
                /\b(site_videos|site|nav|common)\.[a-z_]+/,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('a card', () => {
    const card = (index: number) =>
        within(main().getAllByRole('article')[index]!);

    it('has one link, the length, who made it, the topic and the day', () => {
        show();

        expect(main().getAllByRole('article')).toHaveLength(12);
        expect(card(0).getAllByRole('link')).toHaveLength(1);
        expect(
            card(0).getByRole('link', { name: 'Sample: what diabetes is' }),
        ).toHaveAttribute('href', `/en/videos/${sampleVideoId(1)}`);
        expect(card(0).getByText('Length 4:05')).toBeInTheDocument();
        expect(card(0).getByText('Dorodi')).toBeVisible();
        expect(card(0).getByText(/^Diabetes ·/)).toBeVisible();
        expect(card(0).getByText('22/12/2026')).toHaveAttribute(
            'datetime',
            '2026-12-22',
        );
    });

    it('a doctor as publisher stands with the BMDC number', () => {
        show();

        expect(
            card(1).getByText(
                /Dr\. Farhana Haque \(Sample\) · BMDC SAMPLE-A-00001/,
            ),
        ).toBeVisible();
        expect(card(0).queryByText(/BMDC/)).toBeNull();
    });

    it('every cover waits until it comes near and is decoration', () => {
        show();
        const covers = document.querySelectorAll('main article img');

        expect(covers).toHaveLength(11);
        for (const cover of covers) {
            expect(cover).toHaveAttribute('loading', 'lazy');
            expect(cover).toHaveAttribute('alt', '');
        }
    });

    it('without a cover the title stands on a plain tile, read out once', () => {
        show();
        const title = 'Sample: the vaccine card of a child';

        expect(card(2).getAllByText(title)).toHaveLength(2);
        expect(card(2).getAllByRole('link', { name: title })).toHaveLength(1);
        expect(card(2).getByText('Length 1:02:05')).toBeInTheDocument();
    });
});

describe('search and topics', () => {
    const topics = () => within(main().getByRole('group', { name: 'Topics' }));

    it('"All topics" stands first and is chosen; a topic opens its first page', () => {
        show();
        const [first] = topics().getAllByRole('button');

        expect(first).toHaveAccessibleName('All topics');
        expect(first).toHaveAttribute('aria-pressed', 'true');
        fireEvent.click(
            topics().getByRole('button', { name: 'Blood pressure' }),
        );
        expect(visits()[0]!.slice(0, 2)).toEqual([
            '/en/videos',
            { topic: 'blood_pressure' },
        ]);
    });

    it('a topic keeps the search, "All topics" keeps it too', () => {
        show({ filters: { q: 'sugar', topic: 'diabetes' }, laterPage: true });

        expect(
            topics().getByRole('button', { name: 'Diabetes' }),
        ).toHaveAttribute('aria-pressed', 'true');
        fireEvent.click(topics().getByRole('button', { name: 'All topics' }));
        expect(visits()[0]![1]).toEqual({ q: 'sugar' });
    });

    it('the search is a GET form that works without a script, inside the topic', () => {
        show({ filters: { q: 'sugar', topic: 'diabetes' } });
        const form = main().getByRole('search') as HTMLFormElement;
        const field = within(form).getByRole('searchbox', {
            name: 'Search the videos',
        });

        expect(form).toHaveAttribute('method', 'get');
        expect(form).toHaveAttribute('action', '/en/videos');
        expect(Object.fromEntries(new FormData(form))).toEqual({
            topic: 'diabetes',
            q: 'sugar',
        });
        expect(field).toHaveAttribute('minlength', '2');
        expect(field).toHaveAttribute('maxlength', '60');

        fireEvent.change(field, { target: { value: '  blood ' } });
        fireEvent.submit(form);
        expect(visits()[0]![1]).toEqual({ topic: 'diabetes', q: 'blood' });
    });

    it('an emptied search goes back to the whole list', () => {
        show({ filters: { q: 'sugar', topic: null } });
        fireEvent.change(main().getByRole('searchbox'), {
            target: { value: '' },
        });
        fireEvent.submit(main().getByRole('search'));

        expect(visits()[0]![1]).toEqual({});
    });

    it('no topic has a video: no row of topics', () => {
        show({ topics: [] });

        expect(main().queryByRole('group', { name: 'Topics' })).toBeNull();
    });
});

describe('the pages of the list', () => {
    const hrefOf = (name: string) => {
        const link = main().queryByRole('link', { name });

        return link === null
            ? null
            : new URL(link.getAttribute('href')!, 'https://dorodi.example');
    };

    it('"Older videos" carries the place and what was asked', () => {
        show({ filters: { q: 'sugar', topic: 'diabetes' } });
        const older = hrefOf('Older videos')!;

        expect(older.pathname).toBe('/en/videos');
        expect(Object.fromEntries(older.searchParams)).toEqual({
            topic: 'diabetes',
            q: 'sugar',
            cursor: sampleVideoId(12),
        });
        expect(hrefOf('Newest videos')).toBeNull();
    });

    it('"Newest videos" on every page but the first, without a place', () => {
        show({
            olderCursor: null,
            laterPage: true,
            filters: { q: null, topic: 'diabetes' },
        });

        expect(hrefOf('Older videos')).toBeNull();
        expect(
            Object.fromEntries(hrefOf('Newest videos')!.searchParams),
        ).toEqual({ topic: 'diabetes' });
    });

    it('shows that the next list is on its way, and says so when it does not come', () => {
        show();
        fireEvent.submit(main().getByRole('search'));
        const visit = visits()[0]![2]!;

        act(() => {
            visit.onStart?.({} as never);
        });
        expect(main().getByRole('status')).toHaveAttribute('aria-busy', 'true');
        expect(main().queryAllByRole('article')).toEqual([]);

        let handled: boolean | void = undefined;
        act(() => {
            handled = visit.onHttpException?.({} as never) as boolean | void;
            visit.onFinish?.({} as never);
        });
        expect(handled).toBe(false);
        fireEvent.click(main().getByRole('button', { name: 'Try again' }));
        expect(visits()).toHaveLength(2);
        expect(visits()[1]!.slice(0, 2)).toEqual(visits()[0]!.slice(0, 2));
    });
});

describe('nothing to show', () => {
    it('no video in this language: says so, leads to the other list and to the blog, no search', () => {
        show({ ...noVideos });

        expect(
            main().getByText('There are no health videos in English yet'),
        ).toBeVisible();
        expect(
            main().getByRole('link', { name: 'See the videos in Bangla' }),
        ).toHaveAttribute('href', '/bn/videos');
        expect(
            main().getByRole('link', { name: 'Read the health blog' }),
        ).toHaveAttribute('href', '/en/blog');
        expect(main().queryByRole('search')).toBeNull();
        expect(main().queryByRole('group')).toBeNull();
    });

    it('no video in any language: no link to an empty list', () => {
        show({ ...noVideos, otherLanguageHref: null });

        expect(
            main().queryByRole('link', { name: 'See the videos in Bangla' }),
        ).toBeNull();
    });

    it('a search without a hit: the way back to all videos, the search stays', () => {
        show({
            videos: [],
            olderCursor: null,
            filters: { q: 'zz', topic: null },
        });

        expect(main().getByText('No video matches your search')).toBeVisible();
        expect(
            main().getByRole('link', { name: 'All videos' }),
        ).toHaveAttribute('href', '/en/videos');
        expect(main().getByRole('searchbox')).toHaveValue('zz');
    });
});

it('the health note stands at the foot; the sign-in line only with its route', () => {
    const { unmount } = show();
    expect(
        main().getByText('General information, not personal medical advice.'),
    ).toBeVisible();
    expect(
        main().queryByRole('link', {
            name: 'Sign in to see all health videos',
        }),
    ).toBeNull();
    unmount();

    show({ signedInHref: '/app/videos' });
    expect(
        main().getByRole('link', { name: 'Sign in to see all health videos' }),
    ).toHaveAttribute('href', '/app/videos');
});
