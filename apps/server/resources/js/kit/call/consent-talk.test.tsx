// The consent by voice and the line about the recording (plan-WP-16 decisions 24 and 26): who sees which button, and what is sent.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CallPage, CallState } from '@/types/calls-pages';
import { ConsentTalk, TakeConsentBack } from './consent-talk';
import { RecordingLine } from './recording-line';
import type { CallRoomStore, CallView } from './room-store';
import {
    doctorPage,
    forDoctor,
    patientPage,
    talkingState,
    waitingState,
} from './samples';

const act = vi.fn();
const room = { act } as unknown as CallRoomStore;
const viewOf = (state: Partial<CallState>): CallView =>
    ({
        state: { ...waitingState, ...state },
        isBusy: false,
        problem: null,
    }) as unknown as CallView;
const talk = { step: 'talk', until: '2027-01-15T07:00:00Z' } as const;

function show(
    page: CallPage,
    state: Partial<CallState>,
    locale: 'bn' | 'en' = 'en',
) {
    const props = { page, view: viewOf(state), room };

    return renderKit(
        <>
            <RecordingLine {...props} />
            <ConsentTalk {...props} />
            <TakeConsentBack {...props} />
        </>,
        { locale },
    );
}

beforeEach(() => {
    act.mockReset();
    act.mockResolvedValue({ ok: true, status: 200, data: {} });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the consent by voice, %s',
    (_name, { locale, theme }) => {
        it.each(['doctor', 'patient'] as const)(
            'reads well for the %s',
            async (who) => {
                applyTheme(theme);
                const { container } = show(
                    who === 'doctor' ? doctorPage : patientPage,
                    {
                        consentTalk: talk,
                        recording: 'waits',
                        doctor: who === 'doctor' ? forDoctor : null,
                    },
                    locale,
                );
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('the doctor', () => {
    it('sends "agreed", and in the second step "confirmed", each with a key of its own', async () => {
        const { unmount } = show(doctorPage, {
            consentTalk: talk,
            doctor: forDoctor,
        });
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.agreed'),
            }),
        );
        unmount();
        show(doctorPage, {
            consentTalk: { ...talk, step: 'recorded' },
            doctor: forDoctor,
        });
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.confirmed'),
            }),
        );

        expect(act.mock.calls.map(([, sent]) => sent.body)).toEqual([
            { step: 'agreed' },
            { step: 'confirmed' },
        ]);
        const keys = act.mock.calls.map(
            ([, sent]) => sent.headers['Idempotency-Key'],
        );
        expect(new Set(keys).size).toBe(2);
    });

    it('sends a press again with the same key when the line was dead', async () => {
        act.mockResolvedValue({ ok: false, status: 0 });
        show(doctorPage, { consentTalk: talk, doctor: forDoctor });
        const button = screen.getByRole('button', {
            name: w('en', 'call.consent.agreed'),
        });
        await userEvent.click(button);
        await userEvent.click(button);

        const keys = act.mock.calls.map(
            ([, sent]) => sent.headers['Idempotency-Key'],
        );
        expect(keys).toHaveLength(2);
        expect(keys[0]).toBe(keys[1]);
    });

    it('asks once more before a no ends the call', async () => {
        show(doctorPage, { consentTalk: talk, doctor: forDoctor });
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.refused'),
            }),
        );
        expect(act).not.toHaveBeenCalled();
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.refused'),
            }),
        );
        expect(act.mock.calls[0][1].body).toEqual({ step: 'refused' });
    });

    it('gets the way on without a recording only when the server offers it', async () => {
        const { unmount } = show(doctorPage, {
            recording: 'waits',
            doctor: forDoctor,
        });
        expect(
            screen.queryByRole('button', {
                name: w('en', 'call.recording.go_on'),
            }),
        ).toBeNull();
        unmount();
        show(doctorPage, {
            recording: 'waits',
            doctor: { ...forDoctor, mayBeginWithout: true },
        });
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.recording.go_on'),
            }),
        );
        expect(act).toHaveBeenCalledWith(doctorPage.urls.withoutRecording);
    });
});

describe('the patient', () => {
    it('has no button in the talk, and sees that the call is recorded', () => {
        show(patientPage, { consentTalk: talk, recording: 'runs' });
        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.getByText(w('en', 'call.recording.runs'))).toBeVisible();
        expect(screen.queryByText(w('en', 'call.recording.say'))).toBeNull();
    });

    it('reads that the AI is listening only when the server says so, beside "this call is recorded"', () => {
        const { unmount } = show(patientPage, { recording: 'runs' });
        expect(screen.queryByText(w('en', 'call.ai_listens'))).toBeNull();
        unmount();
        show(patientPage, { recording: 'runs', aiListens: true });
        expect(screen.getByText(w('en', 'call.ai_listens'))).toBeVisible();
        expect(screen.getByText(w('en', 'call.recording.runs'))).toBeVisible();
    });

    it('takes the consent back while the call runs, after one question', async () => {
        show(patientPage, talkingState);
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.back.side'),
            }),
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'call.consent.back.yes'),
            }),
        );
        expect(act).toHaveBeenCalledWith(patientPage.urls.takeConsentBack);
    });

    it('has nothing to take back before the consult has begun', () => {
        show(patientPage, { status: 'waiting' });
        expect(screen.queryByRole('button')).toBeNull();
    });
});
