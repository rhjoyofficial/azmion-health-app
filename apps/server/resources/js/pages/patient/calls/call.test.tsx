// The page of a call for the patient's side (plan-WP-16, group B): what it says before, in between and after, and that a press on
// "Join" is the only way in. The room itself is tested in kit/call/room-store.test.ts, and with two browsers in tests/site.
import { router } from '@inertiajs/react';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    besideAnswer,
    patientPage,
    talkingState,
    waitingState,
} from '@/kit/call/samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { CallPage, CallState } from '@/types/calls-pages';
import PatientCall from './call';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
const live = vi.hoisted(() => ({ say: (_what: string) => {} }));
vi.mock('@/kit/call/live', () => ({
    default: ({ onNews }: { onNews: (what: string) => void }) => {
        live.say = onNews;

        return null;
    },
}));

const asked = (url: string) =>
    requestJson.mock.calls.filter(([address]) => address === url);

function show(
    state: Partial<CallState> = {},
    page: Partial<CallPage> = {},
    locale: 'bn' | 'en' = 'en',
) {
    const now = { ...waitingState, ...state };
    requestJson.mockImplementation(async (url: string) =>
        url.endsWith('/state')
            ? { ok: true, status: 200, data: now }
            : (besideAnswer(url) ?? { ok: true, status: 204, data: null }),
    );

    return renderKit(<PatientCall {...patientPage} {...page} state={now} />, {
        locale,
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Rahima Begum' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the page of a call, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['before', {}],
            [
                'when it rings',
                {
                    ring: {
                        id: 'r1',
                        isRinging: true,
                        endsAt: '2027-01-15T07:00:45Z',
                        declinedAt: null,
                    },
                    waitsFor: null,
                },
            ],
            [
                'after a break',
                {
                    ...talkingState,
                    status: 'interrupted',
                    held: { until: '2027-01-15T07:10:00Z', lost: 'doctor' },
                },
            ],
            [
                'when it is over',
                { status: 'ended', isOver: true, waitsFor: null },
            ],
        ] as const)('%s: axe clean', async (_when, state) => {
            applyTheme(theme);
            const { container } = show(state as Partial<CallState>, {}, locale);
            await expectNoAxeViolations(container);
        });
    },
);

describe('before the call', () => {
    it('names the doctor and says whom it waits for', () => {
        show();

        expect(screen.getByText(/Farhana Haque/)).toBeInTheDocument();
        expect(
            screen.getByText(w('en', 'call.waits.doctor')),
        ).toBeInTheDocument();
    });

    it('says when the room opens, and lets nobody press earlier', () => {
        show({ now: '2027-01-15T06:30:00Z' });

        expect(
            screen.getByText(new RegExp(w('en', 'call.opens_at'))),
        ).toBeInTheDocument();
        expect(
            screen
                .queryByRole('button', { name: w('en', 'call.join') })
                ?.hasAttribute('disabled') ?? true,
        ).toBe(true);
    });

    it('says why the camera is off for whoever saves data, and how to switch it on', () => {
        const { unmount } = show();
        expect(screen.queryByText(w('en', 'call.devices.low_data'))).toBeNull();
        unmount();

        show({}, { media: { ...patientPage.media, startsWithPicture: false } });
        expect(
            screen.getByText(w('en', 'call.devices.low_data')),
        ).toBeVisible();
        expect(
            screen.getByRole('button', {
                name: w('en', 'call.control.picture_on'),
            }),
        ).toBeEnabled();
        expect(
            screen.getByRole('button', {
                name: w('en', 'call.devices.check_sound'),
            }),
        ).toBeEnabled();
    });

    it('asks for no place by itself', async () => {
        show();
        await waitFor(() =>
            expect(asked(patientPage.urls.state).length).toBeGreaterThanOrEqual(
                0,
            ),
        );

        expect(asked(patientPage.urls.token)).toHaveLength(0);
    });
});

describe('the bell', () => {
    const ringing: Partial<CallState> = {
        waitsFor: null,
        ring: {
            id: 'r1',
            isRinging: true,
            endsAt: '2027-01-15T07:00:45Z',
            declinedAt: null,
        },
    };

    it('says who calls, and "not now" tells the doctor', async () => {
        show(ringing);
        expect(
            screen.getByText(
                w('en', 'call.ring.title').replace(
                    '{name}',
                    'Dr. Farhana Haque',
                ),
            ),
        ).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: w('en', 'call.ring.decline') }),
        );

        expect(asked(patientPage.urls.ringDecline!)).toHaveLength(1);
    });

    it('does not ring for a guest', () => {
        show(ringing, { isPatientSide: false, role: 'invitee' });

        expect(
            screen.queryByRole('button', { name: w('en', 'call.ring.accept') }),
        ).toBeNull();
    });
});

it('says that the call is over, and offers no way in any more', () => {
    show({ status: 'ended', isOver: true, waitsFor: null });

    expect(
        screen.getByText(w('en', 'call.end.over.title')),
    ).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: w('en', 'call.join') }),
    ).toBeNull();
    expect(
        screen.queryByRole('button', { name: w('en', 'call.devices.check') }),
    ).toBeNull();
});

describe('beside the call', () => {
    it.each([
        ['messages', patientPage.urls.messages!],
        ['papers', patientPage.urls.papers!],
    ])(
        'asks for the %s, and again when the live line says so',
        async (what, url) => {
            show();
            await waitFor(() => expect(asked(url)).toHaveLength(1));
            const states = asked(patientPage.urls.state).length;

            act(() => live.say(what));

            await waitFor(() => expect(asked(url)).toHaveLength(2));
            expect(asked(patientPage.urls.state)).toHaveLength(states);
        },
    );

    it('keeps the lines and the papers when the call is over', async () => {
        show({ status: 'ended', isOver: true, waitsFor: null });

        await waitFor(() =>
            expect(asked(patientPage.urls.messages!)).toHaveLength(1),
        );
        expect(asked(patientPage.urls.papers!)).toHaveLength(1);
    });
});

describe('asking somebody into the call', () => {
    const invitations = '/app/people/p1/consults/c1/call/invitations';
    const mayInvite = { urls: { ...patientPage.urls, invitations } };
    const title = w('en', 'call.invite.title');

    it('is there for whoever may invite, and asks for the list', async () => {
        show({}, mayInvite);

        expect(screen.getByRole('region', { name: title })).toBeInTheDocument();
        await waitFor(() => expect(asked(invitations)).toHaveLength(1));
    });

    it('is not there for anybody else, nor when the call is over', () => {
        const { unmount } = show();
        expect(screen.queryByRole('region', { name: title })).toBeNull();
        unmount();

        show({ status: 'ended', isOver: true, waitsFor: null }, mayInvite);
        expect(screen.queryByRole('region', { name: title })).toBeNull();
    });
});

describe('another doctor takes the patient of "a doctor now"', () => {
    // oxlint-disable-next-line typescript/unbound-method
    const reload = vi.mocked(router.reload);

    it('asks for the name of the new doctor and for nothing else', async () => {
        show();
        // The live line stands as soon as the parts beside the call have asked.
        await waitFor(() =>
            expect(asked(patientPage.urls.messages!)).toHaveLength(1),
        );
        expect(reload).not.toHaveBeenCalled();

        requestJson.mockImplementation(async (url: string) =>
            url.endsWith('/state')
                ? {
                      ok: true,
                      status: 200,
                      data: { ...waitingState, doctorId: 'd2' },
                  }
                : (besideAnswer(url) ?? { ok: true, status: 204, data: null }),
        );
        act(() => live.say('state'));

        await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
        expect(reload.mock.lastCall?.[0]).toMatchObject({ only: ['doctor'] });
    });
});

it('closes the page for somebody whose right to the call was taken back', async () => {
    show();
    await waitFor(() =>
        expect(asked(patientPage.urls.messages!)).toHaveLength(1),
    );
    requestJson.mockResolvedValue({ ok: false, status: 404, errors: {} });
    act(() => live.say('state'));

    expect(
        await screen.findByText(w('en', 'call.shut.title')),
    ).toBeInTheDocument();
    expect(screen.queryByRole('log')).not.toBeInTheDocument();
});
