// What only the doctor does in a call: start it, ring, end it, call again, and answer "was it enough?" (plan-WP-16 decisions 7, 8, 17).
import { PhoneOutgoing, PhoneOff, Play } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';
import type { CallRoomStore, CallView } from './room-store';

/** After so many calls without an answer the page advises to end (decision 16). */
const CALLS_ENOUGH = 3;
export const NOTE_LONGEST = 500;

export function StartButton({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const { state, isBusy } = view;
    const mine = state.doctor;

    if (
        mine === null ||
        state.isOver ||
        state.status !== 'waiting' ||
        state.room === null ||
        state.room.startedAt !== null
    ) {
        return null;
    }
    const isBlocked = (mine.consentDue && !mine.byVoice) || mine.passOffered;

    return (
        <div className="flex min-w-0 flex-col gap-2">
            {isBlocked ? (
                <Alert
                    tone="warning"
                    title={t(
                        mine.passOffered
                            ? 'call.doctor.pass_offered'
                            : 'call.doctor.consent_due',
                    )}
                />
            ) : mine.byVoice ? (
                <p className="text-body text-text-secondary">
                    {t('call.doctor.by_voice')}
                </p>
            ) : null}
            <Button
                icon={Play}
                loading={isBusy}
                disabled={isBlocked}
                onClick={() => void room.act(page.urls.start)}
                block
            >
                {t('call.doctor.start')}
            </Button>
        </div>
    );
}

export function RingLine({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const { state, isBusy } = view;
    const isStarted = state.room !== null && state.room.startedAt !== null;

    if (!isStarted || state.isOver || state.waitsFor !== 'patient') {
        return null;
    }
    const { ring } = state;
    const tries = state.doctor?.callsWithoutAnswer ?? 0;

    return (
        <div className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4">
            <p role="status" className="text-body text-text-primary">
                {t(
                    ring?.isRinging === true
                        ? 'call.doctor.rings'
                        : ring?.declinedAt != null
                          ? 'call.doctor.declined'
                          : 'call.doctor.no_answer',
                )}
            </p>
            {tries >= CALLS_ENOUGH ? (
                <p className="text-body text-text-warning">
                    {t('call.doctor.many_calls')}
                </p>
            ) : null}
            <Button
                variant="secondary"
                icon={PhoneOutgoing}
                loading={isBusy}
                disabled={ring?.isRinging === true}
                onClick={() => void room.act(page.urls.ring)}
                className="self-start"
            >
                {t('call.doctor.ring_again')}
            </Button>
        </div>
    );
}

/** Always there while the call is open, whatever else is open (RT-24). */
export function EndButton({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const [isAsked, setAsked] = useState(false);

    if (
        page.urls.end === null ||
        view.state.isOver ||
        view.state.room === null
    ) {
        return null;
    }

    return (
        <>
            <Button
                variant="danger"
                icon={PhoneOff}
                onClick={() => setAsked(true)}
            >
                {t('call.doctor.end')}
            </Button>
            <ConfirmDialog
                open={isAsked}
                onOpenChange={setAsked}
                tone="danger"
                title={t('call.doctor.end_title')}
                description={t(
                    view.state.doctor?.endAsks === true
                        ? 'call.doctor.end_short'
                        : 'call.doctor.end_text',
                    { minutes: page.enoughMinutes ?? 0 },
                )}
                confirmLabel={t('call.doctor.end')}
                cancelLabel={t('call.doctor.end_stay')}
                busy={view.isBusy}
                onConfirm={() =>
                    void room.act(page.urls.end).then(() => setAsked(false))
                }
            />
        </>
    );
}

type Answer = 'yes' | 'no';

/** "Did the patient get enough?" */
export function EnoughQuestion({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const [answer, setAnswer] = useState<Answer | null>(null);
    const [note, setNote] = useState('');
    const [missing, setMissing] = useState<'answer' | 'note' | null>(null);
    const [isLate, setLate] = useState(false);
    /** The same press again after a broken line is the same answer. */
    const key = useRef<string | null>(null);
    const box = useRef<HTMLElement>(null);
    const { state, isBusy } = view;
    const question = state.doctor?.question ?? null;

    useEffect(() => {
        if (question === 'open') {
            box.current?.focus({ preventScroll: false });
        }
    }, [question]);

    if (question === null) {
        return isLate ? (
            <Alert tone="info" announce title={t('call.enough.kept')} />
        ) : null;
    }
    const change = (work: () => void) => {
        key.current = null;
        setMissing(null);
        work();
    };
    const send = async () => {
        if (answer === null) {
            setMissing('answer');

            return;
        }

        if (answer === 'no' && note.trim() === '') {
            setMissing('note');

            return;
        }
        key.current ??= crypto.randomUUID();
        const result = await room.act(page.urls.enough, {
            headers: { 'Idempotency-Key': key.current },
            body: {
                is_enough: answer === 'yes',
                ...(answer === 'no' ? { note: note.trim() } : {}),
            },
        });

        if (result?.ok === true) {
            key.current = null;
            setLate(result.data.isInTime === false);
        }
    };

    return (
        <section
            ref={box}
            tabIndex={-1}
            aria-label={t('call.enough.title')}
            className="flex min-w-0 flex-col gap-4 rounded-lg border-2 border-border-focus bg-surface-card p-6 outline-none max-sm:p-4"
        >
            <h2 className="text-h2 text-text-primary">
                {t('call.enough.title')}
            </h2>
            <p className="text-body text-text-secondary">
                {t(
                    question === 'late'
                        ? 'call.enough.late'
                        : 'call.enough.text',
                )}
            </p>
            <RadioGroup<Answer>
                label={t('call.enough.label')}
                value={answer}
                onChange={(value) => change(() => setAnswer(value))}
                error={
                    missing === 'answer' ? t('call.enough.choose') : undefined
                }
                options={[
                    { value: 'yes', label: t('call.enough.yes') },
                    { value: 'no', label: t('call.enough.no') },
                ]}
            />
            {answer === 'no' ? (
                <FormField
                    label={t('call.enough.note')}
                    hint={t('call.enough.note_hint')}
                    error={
                        missing === 'note'
                            ? t('call.enough.note_missing')
                            : undefined
                    }
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={note}
                            maxLength={NOTE_LONGEST}
                            onChange={(event) =>
                                change(() => setNote(event.target.value))
                            }
                        />
                    )}
                </FormField>
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button loading={isBusy} onClick={() => void send()}>
                    {t('call.enough.send')}
                </Button>
                {state.doctor?.canCallAgain === true ? (
                    <CallAgainButton page={page} view={view} room={room} />
                ) : null}
            </div>
        </section>
    );
}

/** A new room, and the doctor goes in with the same press. */
export function CallAgainButton({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();

    return (
        <Button
            variant="secondary"
            icon={PhoneOutgoing}
            loading={view.isBusy}
            onClick={() =>
                void room.act(page.urls.callAgain).then((answer) => {
                    if (answer?.ok === true) {
                        void room.join();
                    }
                })
            }
        >
            {t('call.doctor.call_again')}
        </Button>
    );
}
