// The notice centre (plan-WP-15 decision 16): reading, marking, staying fresh with and without the live line.
import { router } from '@inertiajs/react';
import {
    act,
    fireEvent,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { NoticesPage } from '@/types/notices-pages';
import { NoticeCentre } from './notice-centre';
import { centre, notice, pageOf, rowsOf } from './samples';

const live = vi.hoisted(() => ({
    news: undefined as undefined | (() => void),
    fails: false,
    channel: '',
    event: '',
}));

vi.mock('@/lib/echo', () => ({
    useEcho: (channel: string, event: string, news: () => void) => {
        if (live.fails) {
            throw new Error('no live line');
        }

        Object.assign(live, { channel, event, news });
    },
}));

type Reload = {
    only: string[];
    headers?: Record<string, string>;
    data?: Record<string, string>;
    onStart?: () => void;
    onCancelToken?: (token: { cancel: () => void }) => void;
    onCancel?: () => void;
    onSuccess?: (page: { component: string }) => void;
    onHttpException?: (answer: { status: number }) => boolean;
    onNetworkError?: () => boolean;
    onFinish?: () => void;
};

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const asked = () =>
    reload.mock.calls.map(([options]) => options as unknown as Reload);
const last = () => asked().at(-1)!;
const send = vi.fn<typeof fetch>();
const bodies = () =>
    send.mock.calls.map(
        ([, init]) => JSON.parse(init!.body as string) as unknown,
    );
const cards = () => screen.queryAllByRole('article');
const card = (minute: number) =>
    screen.getByRole('article', { name: `Notice ${minute}` });
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));

/** A page whose props a later answer of the server replaces. */
function open(props: NoticesPage) {
    const view = renderKit(<NoticeCentre {...props} />);
    const answer = (next: NoticesPage) =>
        act(() => {
            const { onSuccess, onFinish } = last();
            view.rerender(<NoticeCentre {...next} />);
            onSuccess?.({ component: 'test' });
            onFinish?.();
        });

    return { ...view, answer };
}

beforeEach(() => {
    Object.assign(live, { news: undefined, fails: false });
    reload.mockReset();
    // oxlint-disable-next-line typescript/unbound-method
    vi.mocked(router.on).mockReturnValue(() => undefined);
    send.mockReset().mockImplementation(() =>
        Promise.resolve(new Response(null, { status: 204 })),
    );
    vi.stubGlobal('fetch', send);
    setPageProps({ auth: { user: { id: 'u1' }, permissions: [] } });
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('a notice', () => {
    it('says that it is new in a word, shows its text and leads to its page', () => {
        open(
            centre([
                notice(9, { href: '/app/family' }),
                notice(8, { isRead: true }),
            ]),
        );

        expect(within(card(9)).getByText('New')).toBeInTheDocument();
        expect(within(card(9)).getByText('Text 9')).toBeInTheDocument();
        expect(
            within(card(9)).getByRole('link', { name: 'Open' }),
        ).toHaveAttribute('href', '/app/family');
        expect(within(card(8)).queryByText('New')).toBeNull();
        expect(within(card(8)).queryByRole('button')).toBeNull();
    });

    it('without text says so in neutral words and leads nowhere', () => {
        open(centre([notice(9, { body: null })]));

        expect(
            within(card(9)).getByText(
                'The details of this message can no longer be shown.',
            ),
        ).toBeInTheDocument();
        expect(within(card(9)).queryByRole('link')).toBeNull();
    });

    it('that is opened is marked as read, and one that was read is not sent again', async () => {
        open(
            centre([
                notice(9, { href: '#there' }),
                notice(8, { href: '#there', isRead: true }),
            ]),
        );

        // In a tab of its own: the page stays, and Inertia asks nobody.
        for (const minute of [9, 8]) {
            fireEvent.click(within(card(minute)).getByRole('link'), {
                ctrlKey: true,
            });
        }

        await waitFor(() => expect(asked()).toHaveLength(1));

        expect(bodies()).toEqual([{ ids: [notice(9).id] }]);
    });
});

describe('marking as read', () => {
    it('marks one at once, keeps the keyboard at it, and asks for the number again', async () => {
        open(centre(rowsOf(9, 8)));

        await userEvent.click(
            within(card(9)).getByRole('button', { name: 'Mark as read' }),
        );

        expect(within(card(9)).queryByText('New')).toBeNull();
        expect(within(card(8)).getByText('New')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Notice 9' })).toHaveFocus();
        expect(send.mock.calls[0]![0]).toBe('/app/notices/read');
        await waitFor(() => expect(asked()).toHaveLength(1));
        expect(last().only).toEqual([
            'list',
            'unread',
            'asOf',
            'unreadNotices',
        ]);
    });

    it('marks all up to the moment the page was made', async () => {
        const { answer } = open(centre(rowsOf(9, 8)));

        await press('Mark all as read');

        expect(bodies()).toEqual([
            { all: true, up_to: '2027-01-15T06:00:00.000000Z' },
        ]);
        expect(screen.queryByText('New')).toBeNull();
        expect(screen.getByText('2 not read yet')).toHaveFocus();
        await waitFor(() => expect(asked()).toHaveLength(1));

        answer(centre(rowsOf(9, 8).map((row) => ({ ...row, isRead: true }))));

        expect(
            screen.getByText('You have read everything.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it.each([
        [
            'the server fails',
            () => Promise.resolve(new Response('no', { status: 500 })),
        ],
        ['the line is dead', () => Promise.reject(new TypeError('offline'))],
    ])('says so and shows it as new again when %s', async (_name, fails) => {
        send.mockImplementation(fails);
        open(centre(rowsOf(9, 9)));

        await press('Mark as read');

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This was not saved.',
        );
        expect(within(card(9)).getByText('New')).toBeInTheDocument();
        expect(asked()).toHaveLength(0);
    });

    it('says after 10 seconds that a marking on a line that hangs was not saved, and can be pressed again', async () => {
        vi.useFakeTimers();
        // As fetch() does it: no answer, until somebody ends the question.
        send.mockImplementation(
            (_url, init) =>
                new Promise((_answer, end) => {
                    init!.signal?.addEventListener('abort', () =>
                        end(new DOMException('ended', 'AbortError')),
                    );
                }),
        );
        open(centre(rowsOf(9, 9)));
        const later = (ms: number) =>
            act(() => vi.advanceTimersByTimeAsync(ms));

        fireEvent.click(screen.getByRole('button', { name: 'Mark as read' }));
        await later(9_900);
        expect(screen.queryByRole('alert')).toBeNull();
        expect(within(card(9)).queryByText('New')).toBeNull();

        await later(200);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This was not saved.',
        );
        expect(within(card(9)).getByText('New')).toBeInTheDocument();
        expect(asked()).toHaveLength(0);

        // The first one may have arrived all the same: the server takes it twice (NoticeReadTest, "keeps the first time").
        send.mockResolvedValue(new Response(null, { status: 204 }));
        fireEvent.click(
            screen.getByRole('button', { name: 'Mark all as read' }),
        );
        await later(0);
        expect(screen.queryByRole('alert')).toBeNull();
        expect(within(card(9)).queryByText('New')).toBeNull();
        expect(asked()).toHaveLength(1);
        // An answer that came in time is not ended afterwards.
        await later(20_000);
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('stays read when an older answer of the server comes later', async () => {
        const { answer } = open(centre(rowsOf(9, 9)));

        await press('Mark as read');
        await waitFor(() => expect(asked()).toHaveLength(1));
        answer(centre(rowsOf(9, 9)));

        expect(within(card(9)).queryByText('New')).toBeNull();
    });
});

describe('staying fresh', () => {
    const later = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

    it('listens on the line of the own login, and asks once for a burst of news, as no activity', async () => {
        const { answer } = open(centre(rowsOf(9, 9)));
        await waitFor(() => expect(live.news).toBeDefined());
        vi.useFakeTimers();

        expect(live).toMatchObject({
            channel: 'users.u1',
            event: '.notification.created',
        });
        act(() => {
            live.news!();
            live.news!();
            live.news!();
        });
        await later(1_000);

        expect(asked()).toHaveLength(1);
        expect(last().headers).toEqual({ 'X-Dorodi-Poll': '1' });

        answer(centre(rowsOf(11, 9)));
        expect(cards()).toHaveLength(3);
        expect(screen.getByRole('status')).toHaveTextContent(
            '2 new notifications',
        );
    });

    it('works without the live line: it asks every minute', async () => {
        live.fails = true;
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        vi.useFakeTimers();
        const { answer } = open(centre(rowsOf(9, 9)));
        await later(55_000);
        expect(cards()).toHaveLength(1);
        expect(asked()).toHaveLength(0);

        await later(10_000);
        expect(asked()).toHaveLength(1);
        answer(centre(rowsOf(10, 9)));
        expect(cards()).toHaveLength(2);

        await later(65_000);
        expect(asked()).toHaveLength(2);
    });

    it('asks nothing while nobody can see it, and at once when somebody comes back', async () => {
        vi.useFakeTimers();
        open(centre(rowsOf(9, 9)));
        const hidden = vi
            .spyOn(document, 'hidden', 'get')
            .mockReturnValue(true);
        await later(300_000);
        expect(asked()).toHaveLength(0);

        hidden.mockReturnValue(false);
        act(() => void document.dispatchEvent(new Event('visibilitychange')));

        expect(asked()).toHaveLength(1);
    });

    it('asks one question at a time, and once more for news that came meanwhile', async () => {
        const { answer } = open(centre(rowsOf(9, 9)));
        await waitFor(() => expect(live.news).toBeDefined());
        vi.useFakeTimers();
        act(() => live.news!());
        await later(1_000);
        act(() => live.news!());
        await later(1_000);
        expect(asked()).toHaveLength(1);

        answer(centre(rowsOf(9, 9)));

        expect(asked()).toHaveLength(2);
    });

    it('keeps the rows when the server does not answer, and tries again a minute later', async () => {
        vi.useFakeTimers();
        open(centre(rowsOf(9, 9)));
        await later(65_000);
        act(() => {
            expect(last().onNetworkError!()).toBe(false);
            expect(last().onHttpException!({ status: 500 })).toBe(false);
            last().onFinish!();
        });
        expect(cards()).toHaveLength(1);

        await later(65_000);
        expect(asked()).toHaveLength(2);
    });

    /** As the client of Inertia ends a question: at once, and it says so. */
    const hang = () => {
        const { onCancelToken, onCancel, onFinish } = last();
        const cancel = vi.fn(() => {
            onCancel?.();
            onFinish?.();
        });
        onCancelToken?.({ cancel });

        return cancel;
    };

    it('ends a question that hangs after 10 seconds without a word, and asks again a minute later', async () => {
        vi.useFakeTimers();
        open(centre(rowsOf(9, 9)));
        await later(60_000);
        expect(asked()).toHaveLength(1);
        const cancel = hang();

        await later(9_000);
        expect(cancel).not.toHaveBeenCalled();
        await later(1_000);
        expect(cancel).toHaveBeenCalledTimes(1);
        expect(cards()).toHaveLength(1);
        expect(screen.queryByRole('alert')).toBeNull();
        expect(asked()).toHaveLength(1);

        await later(50_000);
        expect(asked()).toHaveLength(2);
    });

    it('asks at once for the news that came while a question hung', async () => {
        open(centre(rowsOf(9, 9)));
        await waitFor(() => expect(live.news).toBeDefined());
        vi.useFakeTimers();
        act(() => live.news!());
        await later(1_000);
        hang();
        act(() => live.news!());
        await later(5_000);
        expect(asked()).toHaveLength(1);

        await later(5_000);
        expect(asked()).toHaveLength(2);
    });

    it('drops the question that hangs when somebody comes back, and asks anew', async () => {
        vi.useFakeTimers();
        open(centre(rowsOf(9, 9)));
        await later(60_000);
        const cancel = hang();
        await later(2_000);
        const hidden = vi.spyOn(document, 'hidden', 'get');
        const turn = (away: boolean) => {
            hidden.mockReturnValue(away);
            act(
                () =>
                    void document.dispatchEvent(new Event('visibilitychange')),
            );
        };

        turn(true);
        expect(cancel).not.toHaveBeenCalled();
        turn(false);
        expect(cancel).toHaveBeenCalledTimes(1);
        expect(asked()).toHaveLength(2);

        // The new one is answered: its ten seconds end nothing.
        const second = hang();
        act(() => last().onFinish!());
        await later(30_000);
        expect(second).not.toHaveBeenCalled();
        expect(asked()).toHaveLength(2);
    });
});

describe('older notices', () => {
    it('go under the others, and stay there when the newest are asked again', async () => {
        const first = centre(rowsOf(9, 8), {
            list: pageOf(rowsOf(9, 8), 'c8'),
        });
        const { answer } = open(first);

        await press('Load more');
        expect(last()).toMatchObject({
            only: ['list'],
            data: { cursor: 'c8' },
        });
        answer({ ...first, list: pageOf(rowsOf(7, 6)) });
        expect(cards()).toHaveLength(4);
        expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();

        await userEvent.click(within(card(6)).getByRole('button'));
        await waitFor(() => expect(asked()).toHaveLength(2));
        answer({ ...first, list: pageOf(rowsOf(10, 9), 'c9') });
        expect(cards()).toHaveLength(5);
        expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    });

    it('can be asked again when they did not come', async () => {
        open(centre([], { list: pageOf(rowsOf(9, 8), 'c8') }));

        await press('Load more');
        act(() => {
            last().onStart!();
            last().onNetworkError!();
            last().onFinish!();
        });

        expect(screen.getByRole('alert')).toBeInTheDocument();
        await press('Load more');
        expect(asked()).toHaveLength(2);
    });

    it('says after 10 seconds that a line that hangs did not bring them, and can be asked again', async () => {
        vi.useFakeTimers();
        open(centre([], { list: pageOf(rowsOf(9, 8), 'c8') }));
        const later = (ms: number) =>
            act(() => vi.advanceTimersByTimeAsync(ms));
        const more = () => screen.getByRole('button', { name: 'Load more' });
        /** As the client of Inertia: it starts, and an end by us it says itself. */
        const start = () => {
            const { onStart, onCancelToken, onCancel, onFinish } = last();
            const cancel = vi.fn(() => {
                onCancel?.();
                onFinish?.();
            });
            act(() => {
                onCancelToken?.({ cancel });
                onStart?.();
            });

            return cancel;
        };

        fireEvent.click(more());
        const cancel = start();
        await later(9_900);
        expect(cancel).not.toHaveBeenCalled();
        expect(more()).toHaveAttribute('aria-busy', 'true');
        expect(screen.queryByRole('alert')).toBeNull();

        await later(200);
        expect(cancel).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('alert')).toBeInTheDocument();
        expect(cards()).toHaveLength(2);

        fireEvent.click(more());
        const second = start();
        expect(asked()).toHaveLength(2);
        expect(screen.queryByRole('alert')).toBeNull();
        // An answer that came in time is not ended afterwards.
        act(() => last().onFinish!());
        await later(20_000);
        expect(second).not.toHaveBeenCalled();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('that Inertia itself stops asking for, because the page is left, are no failure', async () => {
        vi.useFakeTimers();
        open(centre([], { list: pageOf(rowsOf(9, 8), 'c8') }));

        fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
        act(() => {
            last().onStart!();
            last().onCancel?.();
            last().onFinish!();
        });
        await act(() => vi.advanceTimersByTimeAsync(20_000));

        expect(screen.queryByRole('alert')).toBeNull();
    });
});

it('says kindly that there is nothing yet', () => {
    open(centre([]));

    expect(screen.getByText('No notifications yet')).toBeInTheDocument();
    expect(screen.getByText('You have read everything.')).toBeInTheDocument();
});

it('says "more than 99" when the server stopped counting', () => {
    open(centre(rowsOf(9, 9), { unread: 100 }));

    expect(screen.getByText('More than 99 not read yet')).toBeInTheDocument();
});
