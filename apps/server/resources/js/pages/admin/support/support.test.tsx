// The desk of support (plan-WP-15 decisions 21 to 23 and 34): what the page showed goes back with "I have seen it" and with an answer,
// a typed answer survives a refusal, and a whole number comes only when somebody asks for it. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import AlarmPhones from './alarm-phones';
import SupportInbox from './index';
import {
    THREAD_URL,
    inboxPage,
    phonesPage,
    taskRow,
    tasksPage,
    threadPage,
    threadRow,
} from './samples';
import SupportTasks from './tasks';
import SupportThread from './thread';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const SHOWN = '2027-01-15T06:00:00.123456Z';
const danger = { isUrgent: true, urgentAt: SHOWN };

const button = (name: string | RegExp) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(THREAD_URL);
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the support desk, %s',
    (_name, look) => {
        it.each([
            [
                'the inbox',
                () => (
                    <SupportInbox
                        {...inboxPage({
                            urgent: [threadRow({ isUrgent: true })],
                            wakesNobody: true,
                            phonesUrl: '/admin/support/alarm-phones',
                        })}
                    />
                ),
            ],
            ['a conversation', () => <SupportThread {...threadPage(danger)} />],
            [
                'a danger word on another page',
                () => (
                    <SupportThread
                        {...threadPage({ isUrgent: true, urgentBefore: 'l-9' })}
                    />
                ),
            ],
            [
                'the tasks',
                () => (
                    <SupportTasks
                        {...tasksPage([
                            taskRow(),
                            taskRow({
                                id: 'k-2',
                                kind: 'danger_message',
                                name: null,
                                phone: null,
                                caseUrl: THREAD_URL,
                            }),
                        ])}
                    />
                ),
            ],
            ['the phones', () => <AlarmPhones {...phonesPage()} />],
            [
                'no phone, and a code that waits',
                () => (
                    <AlarmPhones
                        {...phonesPage({
                            phones: [],
                            waiting: { name: 'Night', phone: '01XXXXXX002' },
                        })}
                    />
                ),
            ],
        ])(
            'has no axe violation, %s',
            async (_what, page) => {
                applyTheme(look.theme);
                const { container } = renderKit(page(), {
                    locale: look.locale,
                });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

describe('what is about their own side', () => {
    const ACTS = [
        'I take it',
        'End the conversation',
        'Send the answer',
        'Write the outcome',
        'Show the whole number',
    ];
    const none = (names: string[]) =>
        names.forEach((name) =>
            expect(screen.queryAllByRole('button', { name })).toEqual([]),
        );

    it('is a row without a link, and says who does it', () => {
        renderKit(
            <SupportInbox
                {...inboxPage({ list: pageOf([threadRow({ url: null })]) })}
            />,
        );
        const table = within(screen.getByRole('table'));

        expect(table.getByText('Rahima Begum')).toBeVisible();
        expect(table.getByText('A colleague does this one')).toBeVisible();
        expect(table.queryByRole('link')).toBeNull();
    });

    it('opens for the danger word alone: to see it and to call, not to answer', () => {
        renderKit(
            <SupportThread {...threadPage({ ...danger, isOwnSide: true })} />,
        );

        expect(button('I have seen it')).toBeVisible();
        expect(button('Show the whole number')).toBeVisible();
        expect(screen.getByText('A colleague does this one')).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
        none(ACTS.slice(0, 3));
    });

    it('is a call with no button', () => {
        renderKit(
            <SupportTasks
                {...tasksPage([
                    taskRow({
                        kind: 'call_back',
                        phone: null,
                        note: null,
                        bookingUrl: null,
                        isOwnSide: true,
                    }),
                ])}
            />,
        );

        expect(
            within(screen.getByRole('table')).getByText(
                'A colleague does this one',
            ),
        ).toBeVisible();
        none(ACTS);
    });
});

describe('a call to the own side when nobody else is there', () => {
    it('may be made, and says why', () => {
        renderKit(
            <SupportTasks
                {...tasksPage([
                    taskRow({
                        kind: 'call_back',
                        bookingUrl: null,
                        caseUrl: null,
                        isOwnSide: true,
                        isNobodyElse: true,
                    }),
                ])}
            />,
        );
        const table = within(screen.getByRole('table'));

        expect(
            table.getByText(
                'This is about you or somebody near you. No other colleague can do it now, so you may call.',
            ),
        ).toBeVisible();
        expect(table.queryByText('A colleague does this one')).toBeNull();
        expect(table.getByRole('button', { name: 'I take it' })).toBeVisible();
        expect(table.queryByRole('link')).toBeNull();
    });
});

describe('a danger word', () => {
    it('is seen only as the page showed it', async () => {
        const user = userEvent.setup();
        renderKit(<SupportThread {...threadPage(danger)} />);
        await user.click(button('I have seen it'));

        expect(post).toHaveBeenCalledWith(
            `${THREAD_URL}/seen`,
            { urgent_at: SHOWN },
            expect.any(Object),
        );
    });

    it.each([
        ['an older page', 'l-9', `${THREAD_URL}?before=l-9`],
        ['the newest page', null, THREAD_URL],
    ])(
        'cannot be called seen where it does not stand, and leads to %s',
        (_where, urgentBefore, href) => {
            renderKit(
                <SupportThread
                    {...threadPage({ isUrgent: true, urgentBefore })}
                />,
            );

            expect(
                screen.queryByRole('button', { name: 'I have seen it' }),
            ).toBeNull();
            expect(
                screen.getByRole('link', { name: 'Show this message' }),
            ).toHaveAttribute('href', href);
        },
    );

    it('goes with the answer, and a refusal leaves what was typed', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <SupportThread {...threadPage(danger)} />,
        );
        const field = screen.getByRole('textbox', { name: /^Your answer/ });
        await user.type(field, 'Call 999 now');
        await user.click(button('Send the answer'));

        expect(post).toHaveBeenCalledWith(
            `${THREAD_URL}/messages`,
            { body: 'Call 999 now', urgent_at: SHOWN },
            expect.any(Object),
        );

        // A newer one came: the server refuses, and the page has loaded the case again.
        const options = post.mock.calls[0]?.[2];
        const words = 'A new message with a danger word has come.';
        options?.onError?.({ form: words });
        options?.onFinish?.(undefined as never);
        const newer = '2027-01-15T06:01:00.000001Z';
        rerender(
            <SupportThread {...threadPage({ ...danger, urgentAt: newer })} />,
        );

        expect(await screen.findByText(words)).toBeVisible();
        expect(field).toHaveValue('Call 999 now');
        await user.click(button('Send the answer'));
        expect(post).toHaveBeenLastCalledWith(
            `${THREAD_URL}/messages`,
            { body: 'Call 999 now', urgent_at: newer },
            expect.any(Object),
        );
    });
});

describe('a task', () => {
    const answer = (status: number, body: unknown) => {
        const fetching = vi.fn(async () =>
            Promise.resolve(
                new Response(JSON.stringify(body), {
                    status,
                    headers: { 'Content-Type': 'application/json' },
                }),
            ),
        );
        vi.stubGlobal('fetch', fetching);

        return fetching;
    };

    it('shows the whole number only after a press', async () => {
        const fetching = answer(200, { phone: '+8801711000123' });
        const user = userEvent.setup();
        renderKit(<SupportTasks {...tasksPage()} />);
        const table = within(screen.getByRole('table'));
        expect(table.getByText('01XXXXXX123')).toBeVisible();
        expect(table.queryByRole('link', { name: /^Call/ })).toBeNull();

        await user.click(
            table.getByRole('button', { name: 'Show the whole number' }),
        );
        expect(
            await table.findByRole('link', { name: /^Call/ }),
        ).toHaveAttribute('href', 'tel:+8801711000123');
        expect(fetching).toHaveBeenCalledWith(
            '/admin/support/tasks/k-1/number',
            expect.objectContaining({ method: 'POST' }),
        );
    });

    it('says so when the number does not come', async () => {
        answer(500, {});
        const user = userEvent.setup();
        renderKit(<SupportTasks {...tasksPage()} />);
        await user.click(
            within(screen.getByRole('table')).getByRole('button', {
                name: 'Show the whole number',
            }),
        );

        expect(
            await screen.findByText('The number did not come. Try again.'),
        ).toBeVisible();
    });

    it('ends only with a word about what happened', async () => {
        const user = userEvent.setup();
        renderKit(<SupportTasks {...tasksPage()} />);
        await user.click(
            within(screen.getByRole('table')).getByRole('button', {
                name: 'Write the outcome',
            }),
        );
        await user.click(button('Save'));
        expect(post).not.toHaveBeenCalled();

        await user.click(
            screen.getByRole('radio', { name: /^Reached, the task is done/ }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /^What happened/ }),
            'Knows it now',
        );
        await user.click(button('Save'));
        expect(post).toHaveBeenCalledWith(
            '/admin/support/tasks/k-1/outcome',
            { reached: true, note: 'Knows it now' },
            expect.any(Object),
        );
    });

    it('of a danger word is worked in its case and nowhere else', () => {
        renderKit(
            <SupportTasks
                {...tasksPage([
                    taskRow({
                        kind: 'danger_message',
                        phone: null,
                        caseUrl: THREAD_URL,
                    }),
                ])}
            />,
        );
        const table = within(screen.getByRole('table'));

        expect(
            table.getByRole('link', { name: 'Open the message' }),
        ).toHaveAttribute('href', THREAD_URL);
        expect(
            table.queryByRole('button', { name: 'Write the outcome' }),
        ).toBeNull();
    });
});

it('says in the inbox that nobody is woken, with the way to the list only for who may change it', () => {
    const { rerender } = renderKit(
        <SupportInbox {...inboxPage({ wakesNobody: true })} />,
    );
    expect(screen.getByText('Nobody is woken at night')).toBeVisible();
    expect(screen.queryByRole('link', { name: 'Add a number' })).toBeNull();

    rerender(
        <SupportInbox
            {...inboxPage({
                wakesNobody: true,
                phonesUrl: '/admin/support/alarm-phones',
            })}
        />,
    );
    expect(screen.getByRole('link', { name: 'Add a number' })).toHaveAttribute(
        'href',
        '/admin/support/alarm-phones',
    );
});
