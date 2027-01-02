// The page of the helper (plan-WP-21, PA-75 and PA-76): 999 is always there, a danger stands above everything and takes the focus, what was
// typed is never lost, one press is one key, and nothing goes to a doctor that the person did not see.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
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
import type { HelperTalk } from '@/types/helper-pages';
import Helper from './index';
import { help, helperLine, helperPage, helperTalk } from './samples';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
vi.mock('@/kit/helper/live', () => ({ default: () => null }));

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const ok = (data: unknown) => ({ ok: true, status: 200, data });
const no = (message: string | null = null) => ({
    ok: false,
    status: 0,
    errors: {},
    code: null,
    message,
});
const sent = (talk: HelperTalk | null, isDanger = false) =>
    ok({ talk, isDanger, isKept: talk !== null });
const danger = helperTalk({ level: 'danger', help });
const button = (name: string | RegExp) => screen.getByRole('button', { name });
const bodies = () => requestJson.mock.calls.map(([, options]) => options?.body);
const ask = async (text: string) => {
    await userEvent.type(screen.getByLabelText(/^Your question/), text);
    await userEvent.click(button('Ask'));
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: null } }, '/app/helper?person=p1');
});
afterEach(() => vi.useRealTimers());

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the helper, %s',
    (_name, look) => {
        it.each([
            ['before a line', helperPage()],
            ['a talk', helperPage({ talk: helperTalk() })],
            ['a danger', helperPage({ talk: danger })],
            [
                'closed',
                helperPage({ isOpen: false, topics: [], medicines: [] }),
            ],
        ])('has no axe violation, %s', async (_state, page) => {
            applyTheme(look.theme);
            const { container } = renderKit(<Helper {...page} />, look);
            await expectNoAxeViolations(container);
        });
    },
);

it('says what it is, whom it is about, and has 999 and the doctors before anything is written', () => {
    renderKit(<Helper {...helperPage()} />);

    expect(
        screen.getByText('A program answers here, not a doctor'),
    ).toBeInTheDocument();
    expect(
        screen.getByRole('heading', { name: 'Your talk about Rahima Begum' }),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Call 999' })).toHaveAttribute(
        'href',
        'tel:999',
    );
    expect(screen.getByRole('link', { name: 'Find a doctor' })).toHaveAttribute(
        'href',
        '/app/people/p1/book/doctors',
    );
});

it('begins the talk with the first line and writes beside every answer that it is no doctor', async () => {
    requestJson
        .mockResolvedValueOnce(ok(helperTalk({ lines: [] })))
        .mockResolvedValueOnce(sent(helperTalk()));
    renderKit(<Helper {...helperPage()} />);
    await ask('My throat is dry.');

    expect(requestJson.mock.calls.map(([url]) => url)).toEqual([
        '/app/helper/talks',
        '/app/helper/talks/t1/messages',
    ]);
    expect(bodies()[0]).toEqual({ person: 'p1' });
    const lines = within(screen.getByRole('list', { name: 'The talk' }));
    expect(lines.getByText('A dry throat')).toBeInTheDocument();
    expect(lines.getAllByText('AI answer, not a doctor')).toHaveLength(1);
    expect(screen.getByLabelText(/^Your question/)).toHaveValue('');
});

it('puts a danger above everything, gives it the focus, and asks no more', async () => {
    requestJson.mockResolvedValueOnce(sent(danger, true));
    renderKit(<Helper {...helperPage({ talk: helperTalk() })} />);
    await ask('I cannot breathe');

    const alert = screen.getByRole('alert');
    expect(alert).toHaveFocus();
    expect(within(alert).getByText('Shasthyo Batayon')).toBeInTheDocument();
    // No hospital is known: the button leads to the page where a place can be chosen.
    expect(
        within(alert).queryByText('Hospitals nearby'),
    ).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/^Your question/)).not.toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: 'Napa 500 mg' }),
    ).not.toBeInTheDocument();
});

it('warns also when nothing of the talk could be read', async () => {
    requestJson.mockResolvedValueOnce(sent(null, true));
    renderKit(<Helper {...helperPage({ talk: helperTalk() })} />);
    await ask('I cannot breathe');

    expect(screen.getByRole('alert')).toHaveFocus();
});

it('begins again when the danger was not meant', async () => {
    requestJson.mockResolvedValueOnce(ok(null));
    renderKit(<Helper {...helperPage({ talk: danger })} />);
    await userEvent.click(button(/It is no emergency/));

    expect(requestJson).toHaveBeenCalledWith('/app/helper/talks/t1/end', {
        body: { isNotMeant: true },
    });
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.getByLabelText(/^Your question/)).toBeInTheDocument();
});

it('keeps what was typed and sends it again with the same key', async () => {
    requestJson.mockResolvedValueOnce(no());
    renderKit(<Helper {...helperPage({ talk: helperTalk() })} />);
    await ask('My throat hurts');

    expect(screen.getByText(/did not reach us/)).toBeInTheDocument();
    expect(screen.getByLabelText(/^Your question/)).toHaveValue(
        'My throat hurts',
    );
    requestJson.mockResolvedValueOnce(sent(helperTalk()));
    await userEvent.click(button('Send again'));

    const [first, second] = bodies();
    expect(first.clientKey).toBeTruthy();
    expect(second).toEqual(first);
    expect(screen.getByLabelText(/^Your question/)).toHaveValue('');
});

it('presses a topic and a medicine', async () => {
    requestJson.mockResolvedValue(sent(helperTalk()));
    renderKit(<Helper {...helperPage({ talk: helperTalk() })} />);
    await userEvent.click(button('A dry throat'));
    await userEvent.click(button('Napa 500 mg'));

    expect(bodies()).toEqual([
        expect.objectContaining({ topic: 'dry_throat' }),
        expect.objectContaining({ medicine: 'm1' }),
    ]);
});

it('asks for the answer that still comes, and says after a while that a doctor can help', async () => {
    vi.useFakeTimers();
    requestJson.mockResolvedValue(ok(helperTalk({ isWaiting: true })));
    renderKit(
        <Helper {...helperPage({ talk: helperTalk({ isWaiting: true }) })} />,
    );
    expect(screen.getByText(/is looking for an answer/)).toBeInTheDocument();
    await act(() => vi.advanceTimersByTimeAsync(9_000));

    expect(screen.getByText(/A doctor can help you now/)).toBeInTheDocument();
    expect(requestJson).toHaveBeenCalledWith('/app/helper/talks/t1', {
        method: 'GET',
        headers: { 'X-Dorodi-Poll': '1' },
    });
    requestJson.mockResolvedValue(ok(helperTalk()));
    await act(() => vi.advanceTimersByTimeAsync(5_000));
    expect(
        screen.queryByText(/is looking for an answer/),
    ).not.toBeInTheDocument();
});

it('shows the lines that go to a doctor and leaves out what is not ticked', async () => {
    const talk = helperTalk({
        lines: [
            helperLine({ id: 'q1', isMe: true, text: 'My throat is dry.' }),
            helperLine({ id: 'q2', isMe: true, text: 'I am very sad.' }),
        ],
    });
    requestJson.mockResolvedValue(
        ok({ id: 'c1', url: '/app/doctor-chats/c1' }),
    );
    renderKit(<Helper {...helperPage({ talk })} />);
    await userEvent.click(button('Send this to a doctor on duty'));
    await userEvent.click(
        screen.getByRole('checkbox', { name: 'I am very sad.' }),
    );
    await userEvent.click(button('Send to the doctor'));

    expect(requestJson).toHaveBeenCalledWith('/app/helper/talks/t1/send', {
        body: { lines: ['q1'] },
    });
    await waitFor(() =>
        expect(visit).toHaveBeenCalledWith('/app/doctor-chats/c1'),
    );
});

it.each([
    [
        'nobody is on duty',
        { canSend: true, isOnDuty: false, feeTaka: 0, chatId: null, fee: null },
        /No doctor is on duty/,
    ],
    [
        'it was sent already',
        { canSend: true, isOnDuty: true, feeTaka: 0, chatId: 'c1', fee: null },
        'See what you sent to a doctor',
    ],
])('says so when %s', (_state, doctor, words) => {
    renderKit(<Helper {...helperPage({ talk: helperTalk({ doctor }) })} />);

    expect(screen.getByText(words)).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: 'Send this to a doctor on duty' }),
    ).not.toBeInTheDocument();
});

// Finding 67: the page of the case said "not with a doctor yet" while the helper said that it had gone.
it('says that a case waits for its payment, with the way to pay', () => {
    const doctor = {
        canSend: true,
        isOnDuty: true,
        feeTaka: 200,
        chatId: 'c1',
        fee: {
            taka: 200,
            payBy: '2027-01-15T06:15:00Z',
            payUrl: '/app/people/p1/doctor-chats/c1/pay',
        },
    };
    renderKit(<Helper {...helperPage({ talk: helperTalk({ doctor }) })} />);

    expect(
        screen.getByText('This is not with a doctor yet: 200৳ is open'),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Pay 200৳' })).toHaveAttribute(
        'href',
        '/app/people/p1/doctor-chats/c1/pay',
    );
    expect(
        screen.getByRole('link', { name: 'See what you sent to a doctor' }),
    ).toHaveAttribute('href', '/app/doctor-chats/c1');
});

it('says what sending costs before it is sent', async () => {
    const doctor = {
        canSend: true,
        isOnDuty: true,
        chatId: null,
        fee: null,
    };
    const open = async (feeTaka: number) => {
        const { unmount } = renderKit(
            <Helper
                {...helperPage({
                    talk: helperTalk({ doctor: { ...doctor, feeTaka } }),
                })}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Send this to a doctor on duty',
            }),
        );
        const { textContent } = screen.getByText(/Only your own lines go/);
        unmount();

        return textContent;
    };

    expect(await open(0)).toContain('It is free.');
    const costs = await open(200);
    expect(costs).toContain('200');
    expect(costs).not.toContain('It is free.');
});

it('reads a value of a report out when its button is pressed, and shows no such button without one', async () => {
    requestJson.mockResolvedValue(sent(helperTalk()));
    const { unmount } = renderKit(<Helper {...helperPage()} />);
    expect(screen.queryByText(/Values from the reports/)).toBeNull();
    unmount();

    const values = [
        {
            id: 'v1',
            nameBn: 'HbA1c',
            nameEn: 'HbA1c',
            at: '2027-01-10T05:00:00Z',
        },
    ];
    renderKit(<Helper {...helperPage({ values, talk: helperTalk() })} />);
    await userEvent.click(button('HbA1c'));

    expect(bodies()).toEqual([expect.objectContaining({ value: 'v1' })]);
});
