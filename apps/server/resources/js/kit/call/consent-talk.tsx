// The consent by voice (plan-WP-16 decision 24): the two talk, nothing is recorded; then the patient says yes once more on the recording.
// And the way back: while the call runs the patient's side, or the doctor who heard it, takes the consent back.
import { useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { formatClock } from '@/kit/booking/clock';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';
import { secondsBetween, useServerNow } from './clock';
import type { CallRoomStore, CallView } from './room-store';

type Props = { page: CallPage; view: CallView; room: CallRoomStore };
type Step = 'agreed' | 'confirmed' | 'refused';

export function ConsentTalk({ page, view, room }: Props) {
    const { t, digits } = useI18n();
    const now = useServerNow(view.state.now);
    const [isRefusing, setIsRefusing] = useState(false);
    /** The same press again after a broken line is the same step. */
    const press = useRef<{ step: Step; key: string } | null>(null);
    const talk = view.state.consentTalk;

    if (talk === null) {
        return null;
    }
    const isDoctor = page.urls.spokenConsent !== null;
    const who = isDoctor ? 'doctor' : 'side';
    const send = async (step: Step) => {
        if (press.current?.step !== step) {
            press.current = { step, key: crypto.randomUUID() };
        }
        const answer = await room.act(page.urls.spokenConsent, {
            headers: { 'Idempotency-Key': press.current.key },
            body: { step },
        });

        if (answer !== null && answer.status !== 0) {
            press.current = null;
        }
        setIsRefusing(false);
    };

    return (
        <section
            aria-label={t('call.consent.title')}
            className="flex min-w-0 flex-col gap-3 rounded-lg border-2 border-border-focus bg-surface-card p-4"
        >
            <div className="flex min-w-0 flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-h3 text-text-primary">
                    {t('call.consent.title')}
                </h2>
                {talk.until === null ? null : (
                    <span
                        role="timer"
                        aria-label={t('call.consent.left')}
                        className="text-body-strong tabular-nums"
                    >
                        {formatClock(secondsBetween(now, talk.until), digits)}
                    </span>
                )}
            </div>
            <p role="status" className="text-body text-text-primary">
                {t(`call.consent.${who}.${talk.step}`)}
            </p>
            {isDoctor ? (
                <>
                    <blockquote className="border-l-4 border-border-strong pl-3 text-body-strong text-text-primary">
                        {t(`call.consent.ask.${talk.step}`)}
                    </blockquote>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            loading={view.isBusy}
                            onClick={() =>
                                void send(
                                    talk.step === 'talk'
                                        ? 'agreed'
                                        : 'confirmed',
                                )
                            }
                        >
                            {t(
                                talk.step === 'talk'
                                    ? 'call.consent.agreed'
                                    : 'call.consent.confirmed',
                            )}
                        </Button>
                        <Button
                            variant="secondary"
                            onClick={() => setIsRefusing(true)}
                        >
                            {t('call.consent.refused')}
                        </Button>
                    </div>
                    <ConfirmDialog
                        open={isRefusing}
                        onOpenChange={setIsRefusing}
                        tone="danger"
                        title={t('call.consent.refused_title')}
                        description={t('call.consent.refused_text')}
                        confirmLabel={t('call.consent.refused')}
                        busy={view.isBusy}
                        onConfirm={() => void send('refused')}
                    />
                </>
            ) : null}
        </section>
    );
}

export function TakeConsentBack({ page, view, room }: Props) {
    const { t } = useI18n();
    const [isAsked, setIsAsked] = useState(false);
    const { state } = view;

    if (
        page.urls.takeConsentBack === null ||
        state.status !== 'in_progress' ||
        state.room === null
    ) {
        return null;
    }
    const who = page.isPatientSide ? 'side' : 'doctor';

    return (
        <>
            <Button
                variant="ghost"
                className="self-start"
                onClick={() => setIsAsked(true)}
            >
                {t(`call.consent.back.${who}`)}
            </Button>
            <ConfirmDialog
                open={isAsked}
                onOpenChange={setIsAsked}
                tone="danger"
                title={t(`call.consent.back.${who}`)}
                description={t('call.consent.back.text')}
                confirmLabel={t('call.consent.back.yes')}
                cancelLabel={t('call.consent.back.no')}
                busy={view.isBusy}
                onConfirm={() =>
                    void room
                        .act(page.urls.takeConsentBack)
                        .then(() => setIsAsked(false))
                }
            />
        </>
    );
}
