// The page of a call for the doctor (plan-WP-16, group C): the patient, the checklist, the question after a short call. The room
// itself is tested in kit/call/room-store.test.ts, and with two browsers in tests/site.
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    besideAnswer,
    doctorPage,
    forDoctor,
    talkingState,
} from '@/kit/call/samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { CallState } from '@/types/calls-pages';
import DoctorCall from './call';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
const live = vi.hoisted(() => ({ say: (_what: string) => {} }));
vi.mock('@/kit/call/live', () => ({
    default: ({ onNews }: { onNews: (what: string) => void }) => {
        live.say = onNews;

        return null;
    },
}));

const sent = (url: string) =>
    requestJson.mock.calls.filter(([address]) => address === url);

function show(state: Partial<CallState> = {}, locale: 'bn' | 'en' = 'en') {
    const now = { ...doctorPage.state, ...state };
    requestJson.mockImplementation(async (url: string) =>
        url.endsWith('/state')
            ? { ok: true, status: 200, data: now }
            : (besideAnswer(url) ?? {
                  ok: true,
                  status: 200,
                  data: { state: now },
              }),
    );

    return renderKit(<DoctorCall {...doctorPage} state={now} />, { locale });
}

const asksEnough: Partial<CallState> = {
    ...talkingState,
    status: 'ended',
    isOver: true,
    room: null,
    doctor: { ...forDoctor, question: 'open' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Farhana Haque' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the room of the doctor, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['before', {}],
            ['with the question after a short call', asksEnough],
        ] as const)('%s: axe clean', async (_when, state) => {
            applyTheme(theme);
            const { container } = show(state as Partial<CallState>, locale);
            await expectNoAxeViolations(container);
        });
    },
);

describe('the way from the call to the prescription', () => {
    it('stands there once the call is over', () => {
        show(asksEnough);

        expect(
            screen.getByRole('link', { name: w('en', 'call.end.over.write') }),
        ).toHaveAttribute('href', '/console/consults/c1/prescription');
    });

    it.each([
        ['while they talk', talkingState],
        [
            'when the consult was cancelled',
            { ...asksEnough, status: 'cancelled' },
        ],
    ] as const)('is not there %s', (_when, state) => {
        show(state as Partial<CallState>);

        expect(
            screen.queryByRole('link', {
                name: w('en', 'call.end.over.write'),
            }),
        ).toBeNull();
    });
});

it('shows whom the doctor treats', () => {
    show();

    expect(screen.getByText(/Rahima Begum/)).toBeInTheDocument();
    expect(screen.getByText(/36 years/)).toBeInTheDocument();
    expect(
        screen.getByText(w('en', 'call.waits_doctor.patient')),
    ).toBeInTheDocument();
});

it('sends a tick of the checklist once', async () => {
    show();
    await userEvent.click(
        screen.getByRole('checkbox', {
            name: w('en', 'call.checklist.said_name_degree'),
        }),
    );

    await waitFor(() =>
        expect(sent(doctorPage.urls.checklist!)).toHaveLength(1),
    );
    expect(sent(doctorPage.urls.checklist!)[0]![1]).toMatchObject({
        method: 'PUT',
        body: { key: 'said_name_degree', state: 'done' },
    });
});

describe('after a short call', () => {
    it('asks whether it was enough, and wants a sentence for "no"', async () => {
        show(asksEnough);
        await userEvent.click(
            screen.getByRole('radio', { name: w('en', 'call.enough.no') }),
        );
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'call.enough.send') }),
        );
        expect(
            screen.getByText(w('en', 'call.enough.note_missing')),
        ).toBeInTheDocument();
        expect(sent(doctorPage.urls.enough!)).toHaveLength(0);

        await userEvent.type(
            screen.getByRole('textbox', {
                name: new RegExp(w('en', 'call.enough.note')),
            }),
            'The picture was gone.',
        );
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'call.enough.send') }),
        );

        await waitFor(() =>
            expect(sent(doctorPage.urls.enough!)).toHaveLength(1),
        );
    });
});

describe('beside the call', () => {
    it.each([
        ['messages', doctorPage.urls.messages!],
        ['papers', doctorPage.urls.papers!],
    ])(
        'asks for the %s, and again when the live line says so',
        async (what, url) => {
            show();
            await waitFor(() => expect(sent(url)).toHaveLength(1));
            const states = sent(doctorPage.urls.state).length;

            act(() => live.say(what));

            await waitFor(() => expect(sent(url)).toHaveLength(2));
            expect(sent(doctorPage.urls.state)).toHaveLength(states);
        },
    );

    it('keeps the lines and the papers when the call is over', async () => {
        show(asksEnough);

        await waitFor(() =>
            expect(sent(doctorPage.urls.messages!)).toHaveLength(1),
        );
        expect(sent(doctorPage.urls.papers!)).toHaveLength(1);
    });
});

it('takes everything of the patient off the page when the consult is no longer theirs', async () => {
    show();
    requestJson.mockImplementation(async (url: string) =>
        url === doctorPage.urls.messages!
            ? {
                  ok: true,
                  status: 200,
                  data: {
                      messages: [
                          {
                              id: 'm1',
                              body: 'My chest hurts since Monday',
                              name: 'Rahima Begum',
                              isMe: false,
                              isDoctor: false,
                              sentAt: '2027-01-15T07:05:00Z',
                          },
                      ],
                      isOpen: true,
                      hasMore: false,
                      takenOver: null,
                  },
              }
            : besideAnswer(url),
    );
    act(() => live.say('messages'));
    expect(
        await screen.findByText('My chest hurts since Monday'),
    ).toBeInTheDocument();

    requestJson.mockResolvedValue({ ok: false, status: 404, errors: {} });
    act(() => live.say('state'));

    expect(
        await screen.findByText(w('en', 'call.shut.title')),
    ).toBeInTheDocument();
    expect(
        screen.queryByText('My chest hurts since Monday'),
    ).not.toBeInTheDocument();
    expect(screen.queryByText(/Rahima Begum/)).not.toBeInTheDocument();
    expect(
        screen.getByRole('link', { name: w('en', 'call.back') }),
    ).toHaveAttribute('href', doctorPage.urls.back);
});
