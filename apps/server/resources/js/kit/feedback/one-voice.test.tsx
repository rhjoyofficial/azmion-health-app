// A failure is said once, and somebody says it (join of WP-18a with the failed writes). Two can speak: the note of a page
// (failed.tsx), where a frame of a signed-in page listens, and the message for the whole app (hooks/server-words.ts). Each
// failure, for a write, for the page behind it and for a list in the background, in a frame and without one. The REAL Inertia
// router over a fake network, and everything that app.tsx mounts beside a page.
import { router } from '@inertiajs/react';
import { act, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { AdminPage } from '@/kit/layouts/admin-page';
import { signedIn } from '@/kit/test/accounts';
import {
    noAnswer,
    pageAnswer,
    rawAnswer,
    useFakeNetwork,
} from '@/kit/test/dead-line';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { noteWhoAsked } from '@/lib/who-asked';
import OfficeBookings from '@/pages/admin/bookings/index';
import { officeList, toCall } from '@/pages/admin/bookings/samples';
import { KitToaster, toast } from './toast';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const network = useFakeNetwork();
const LIMIT = 'Too many tries. Try again in 12 minutes.';
const NOTE = {
    write: w('en', 'feedback.failed.change'),
    part: w('en', 'feedback.failed.part'),
};
const MESSAGE = {
    unknown: w('en', 'feedback.failed_answer.unknown'),
    refused: w('en', 'feedback.failed_answer.refused'),
    not_opened: w('en', 'feedback.failed_answer.not_opened'),
};
const EXPIRED = w('en', 'feedback.error_page.419.message');

type Who = 'the write' | 'the page behind it' | 'a list in the background';
/** `note`: said on the page where a frame listens. The rest: the message, with and without a frame. */
type Voice = { note?: keyof typeof NOTE; message: string };

beforeAll(() => {
    // jsdom has no <dialog> methods; the white box of Inertia opens with them.
    Object.assign(HTMLDialogElement.prototype, {
        showModal(this: HTMLDialogElement) {
            this.setAttribute('open', '');
        },
        close(this: HTMLDialogElement) {
            this.removeAttribute('open');
        },
    });
    // As kit/theme/kit-root.tsx does it, once.
    noteWhoAsked();
});

beforeEach(() => {
    signedIn({}, '/start');
});

afterEach(() => {
    act(() => {
        toast.dismiss();
    });
    document.querySelector('dialog')?.remove();
});

/** What the server answers, with the header of SayWhatFailed. */
function failing(status: number, who: Who) {
    const answer =
        status === 429
            ? rawAnswer(429, { title: LIMIT })
            : who === 'the page behind it' &&
                [403, 404, 500, 503].includes(status)
              ? pageAnswer({}, status)
              : rawAnswer(status);

    return async (path: string, method: string) => {
        const plain = await answer(path, method);

        return {
            ...plain,
            headers: {
                ...plain.headers,
                'x-dorodi-failed': who === 'the write' ? 'POST' : 'GET',
            },
        };
    };
}

/** 419: ErrorPages sends the write back with an error without words, and a flash that says it. */
const expired =
    () =>
    async (path: string, method: string): ReturnType<typeof noAnswer> => {
        const page = await pageAnswer({ errors: { expired: '' } })(
            path,
            method,
        );

        return {
            ...page,
            data: JSON.stringify({
                ...(JSON.parse(page.data) as object),
                flash: { toast: { type: 'error', message: EXPIRED } },
            }),
        };
    };

const unknown: Voice = { note: 'write', message: MESSAGE.unknown };
const part: Voice = { note: 'part', message: MESSAGE.not_opened };

const cases: [
    string,
    Record<Who, [reply: typeof noAnswer, voice: Voice] | null>,
][] = [
    ...[500, 502, 503].map(
        (status) =>
            [
                String(status),
                {
                    'the write': [failing(status, 'the write'), unknown],
                    'the page behind it': [
                        failing(status, 'the page behind it'),
                        unknown,
                    ],
                    'a list in the background': [
                        failing(status, 'a list in the background'),
                        part,
                    ],
                },
            ] as (typeof cases)[number],
    ),
    ...[403, 404].map(
        (status) =>
            [
                String(status),
                {
                    'the write': [
                        failing(status, 'the write'),
                        { message: MESSAGE.refused },
                    ],
                    'the page behind it': [
                        failing(status, 'the page behind it'),
                        unknown,
                    ],
                    'a list in the background': [
                        failing(status, 'a list in the background'),
                        { message: MESSAGE.not_opened },
                    ],
                },
            ] as (typeof cases)[number],
    ),
    [
        '413',
        {
            'the write': [
                failing(413, 'the write'),
                { message: MESSAGE.unknown },
            ],
            'the page behind it': [failing(413, 'the page behind it'), unknown],
            'a list in the background': [
                failing(413, 'a list in the background'),
                { message: MESSAGE.not_opened },
            ],
        },
    ],
    [
        '419',
        {
            'the write': [expired(), { message: EXPIRED }],
            'the page behind it': [failing(419, 'the page behind it'), unknown],
            'a list in the background': [
                failing(419, 'a list in the background'),
                { message: MESSAGE.not_opened },
            ],
        },
    ],
    [
        '429',
        {
            'the write': [failing(429, 'the write'), { message: LIMIT }],
            'the page behind it': [failing(429, 'the page behind it'), unknown],
            'a list in the background': [
                failing(429, 'a list in the background'),
                { message: LIMIT },
            ],
        },
    ],
    [
        'a dead line',
        {
            'the write': [noAnswer, unknown],
            // The browser follows the redirect by itself: one dead line, the same as for the write.
            'the page behind it': null,
            'a list in the background': [noAnswer, part],
        },
    ],
];

const frames: [string, boolean, ReactNode][] = [
    [
        'the frame of the console',
        true,
        <AuthWorkArea key="1" surface="console" title="Test" activeKey="home">
            <p>Page</p>
        </AuthWorkArea>,
    ],
    [
        'a page of the staff',
        true,
        <AdminPage key="2" title="Test">
            <p>Page</p>
        </AdminPage>,
    ],
    [
        'the bookings of the office',
        true,
        <OfficeBookings key="3" {...officeList([toCall])} />,
    ],
    ['a page without a frame', false, <p key="4">Page</p>],
];

/** Every place where one of these words stands, and what kind of place it is. */
function voices() {
    const words = [...Object.values(NOTE), ...Object.values(MESSAGE), LIMIT];

    return [...words, EXPIRED].flatMap((text) =>
        screen
            .queryAllByText(text)
            .map((node) => [
                node.closest('[data-testid="kit-toast"]') ? 'message' : 'note',
                text,
            ]),
    );
}

const all = frames.flatMap(([frame, hasNote, page]) =>
    cases.flatMap(([failure, byWho]) =>
        Object.entries(byWho).flatMap(([who, play]) =>
            play === null
                ? []
                : [[frame, failure, who as Who, hasNote, page, play] as const],
        ),
    ),
);

describe('said once', () => {
    it.each(all)(
        '%s, %s: %s',
        async (_frame, _failure, who, hasNote, page, [reply, voice]) => {
            network.reply = reply;
            renderKit(
                <>
                    {page}
                    <KitToaster />
                </>,
            );
            act(() => {
                if (who === 'a list in the background') {
                    router.reload({ only: ['rows'] });
                } else {
                    router.post('/write');
                }
            });
            const isOnThePage = hasNote && voice.note !== undefined;
            const expected = [
                isOnThePage
                    ? ['note', NOTE[voice.note!]]
                    : ['message', voice.message],
            ];
            await waitFor(() => expect(voices()).toEqual(expected));
            // Whoever comes later would be the second voice.
            await act(() => new Promise((done) => setTimeout(done, 30)));

            expect(voices()).toEqual(expected);
            expect(document.querySelector('dialog, iframe')).toBeNull();
        },
    );
});

// "Pay" with words and a recording that are not saved sends one after the other: the second goes out from the answer to the first,
// before Inertia has ended the first. That one is not left behind, its page has told what became of it.
describe('a page that says it itself and sends the next write at once', () => {
    it.each<[string, typeof noAnswer]>([
        ['a server that failed', failing(500, 'the write')],
        ['a dead line', noAnswer],
    ])('has the only word about the first one: %s', async (_name, reply) => {
        network.reply = reply;
        renderKit(
            <>
                {frames[0]![2]}
                <KitToaster />
            </>,
        );
        const next = () => {
            router.post(
                '/next',
                {},
                { onHttpException: () => false, onNetworkError: () => false },
            );

            return false;
        };
        act(() => {
            router.post(
                '/write',
                {},
                { onHttpException: next, onNetworkError: next },
            );
        });
        await waitFor(() =>
            expect(network.sent).toEqual(['post /write', 'post /next']),
        );
        await act(() => new Promise((done) => setTimeout(done, 30)));

        expect(voices()).toEqual([]);
        expect(screen.queryByText(w('en', 'feedback.failed.left'))).toBeNull();
    });
});
