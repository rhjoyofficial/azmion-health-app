// One public video (plan-WP-10 decisions 24 and 24a). The player itself: kit/media/video-player.test.tsx.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import {
    siteVideoCards,
    siteVideoProps,
} from '@/kit/test/site-fixtures-videos';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import type { SiteVideoPageProps } from '@/types/site-videos';
import Video from './video';

beforeEach(() => {
    vi.spyOn(window.screen, 'width', 'get').mockReturnValue(1440);
    vi.spyOn(window.screen, 'height', 'get').mockReturnValue(900);
    vi.spyOn(HTMLMediaElement.prototype, 'load').mockReturnValue(undefined);
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
});

afterEach(() => {
    Reflect.deleteProperty(navigator, 'clipboard');
});

function show(
    changes: Partial<SiteVideoPageProps> = {},
    locale: Locale = 'en',
) {
    setPageProps(siteProps(locale), `/${locale}/videos/x`);

    return renderKit(<Video {...siteVideoProps(locale, changes)} />, {
        locale,
    });
}

const main = () => within(screen.getByRole('main'));
const film = () => document.querySelector('video')!;
const press = () =>
    fireEvent.click(main().getByRole('button', { name: 'Play' }));
const asked = () => vi.mocked(router).visit.mock.calls;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    '%s',
    (_name, look) => {
        it('one h1, axe clean, no bare key', async () => {
            applyTheme(look.theme);
            const { container } = show({}, look.locale);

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

describe('the words', () => {
    it('title, who made it, topic as a link, day, health note, description with its lines', () => {
        show();

        expect(
            main().getByRole('heading', {
                level: 1,
                name: 'Sample: what diabetes is',
            }),
        ).toBeVisible();
        expect(main().getAllByText('Dorodi')[0]).toBeVisible();
        expect(main().getByRole('link', { name: 'Diabetes' })).toHaveAttribute(
            'href',
            '/en/videos?topic=diabetes',
        );
        expect(main().getAllByText('22/12/2026')[0]).toHaveAttribute(
            'datetime',
            '2026-12-22',
        );
        expect(
            main().getByText(
                'General information, not personal medical advice.',
            ),
        ).toBeVisible();
        const text = main().getByText(/A sample video, for testing only\./);
        expect(text).toHaveClass('whitespace-pre-line');
        expect(text.textContent).toContain('\n');
    });

    it('a description is text: a tag in it is printed, not run', () => {
        show({ description: '<b>bold</b> https://dorodi.example/x' });

        expect(
            main().getByText('<b>bold</b> https://dorodi.example/x'),
        ).toBeVisible();
        expect(
            main().queryByRole('link', { name: /dorodi\.example/ }),
        ).toBeNull();
    });

    it('what is not there leaves no gap: no topic, no description, no other video', () => {
        show({ topic: null, description: null, more: [] });

        expect(
            main().queryByRole('heading', { name: 'More videos' }),
        ).toBeNull();
        expect(
            main().getByRole('link', { name: 'All videos' }),
        ).toHaveAttribute('href', '/en/videos');
    });

    it('a doctor as publisher stands with the BMDC number', () => {
        show({ publisher: siteVideoCards('en')[1]!.publisher });

        expect(
            main().getAllByText(/Dr\. Farhana Haque \(Sample\) · BMDC/)[0],
        ).toBeVisible();
    });

    it('the address to copy is the canonical one', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });
        show();

        fireEvent.click(main().getByRole('button', { name: 'Copy link' }));
        await waitFor(() =>
            expect(main().getByText('Link copied')).toBeVisible(),
        );
        expect(writeText.mock.calls).toEqual([
            [siteVideoProps('en').seo.canonical],
        ]);
    });

    it('more videos: eight cards, each a link', () => {
        show();
        const more = within(
            main().getByRole('region', { name: 'More videos' }),
        );

        expect(more.getAllByRole('article')).toHaveLength(8);
        expect(more.getAllByRole('link')).toHaveLength(8);
    });
});

describe('the press', () => {
    const answer = (props: object) =>
        act(async () => {
            const visit = asked().at(-1)![1]!;
            visit.onSuccess?.({ props } as never);
            visit.onFinish?.({} as never);
        });

    it('asks this same page for the prop `play` alone', async () => {
        show();
        expect(asked()).toEqual([]);
        press();

        expect(asked()).toHaveLength(1);
        expect(asked()[0]![0]).toBe(window.location.href);
        expect(asked()[0]![1]).toMatchObject({
            only: ['play'],
            preserveState: true,
            preserveScroll: true,
        });
        await answer({ play: { standard: '/s?n=1', lowData: '/l?n=1' } });
        await waitFor(() => expect(film()).toHaveAttribute('src', '/s?n=1'));
    });

    it('never uses addresses the page came with ("back" may bring old ones)', async () => {
        show({
            play: {
                standard: '/old',
                lowData: '/old-low',
                expiresAt: '2026-12-01T00:00:00Z',
            },
        });
        expect(film()).not.toHaveAttribute('src');
        press();
        expect(asked()).toHaveLength(1);
        expect(film()).not.toHaveAttribute('src');

        await answer({ play: { standard: '/new', lowData: '/new-low' } });
        expect(film()).toHaveAttribute('src', '/new');
    });

    it.each([
        [404, {}, 'This video is no longer available'],
        [429, { 'retry-after': '9' }, 'Trying again in 9 seconds'],
        [500, {}, 'The video could not be loaded'],
    ])(
        'a refusal %i is told by the player, not by the box of the client',
        async (status, headers, words) => {
            show();
            press();
            let handled: unknown;
            await act(async () => {
                handled = asked()[0]![1]!.onHttpException?.({
                    status,
                    headers,
                    data: '',
                } as never);
            });

            expect(handled).toBe(false);
            expect(main().getByText(new RegExp(words))).toBeVisible();
        },
    );

    it.each([
        ['no network', 'onNetworkError'],
        ['a visit that was cancelled', 'onFinish'],
    ] as const)('%s: could not be loaded', async (_name, event) => {
        show();
        press();
        await act(async () => {
            asked()[0]![1]![event]?.({} as never);
        });

        expect(main().getByRole('alert')).toHaveTextContent(
            'The video could not be loaded',
        );
    });
});
