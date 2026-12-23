// What the reader can do with the open offer (plan-WP-11 decision 30): answer the one of the other
// side with yes, another amount or no, or take back the own one. A yes makes the price at once or on
// its day, so each step asks once more. Staff give a reason every time; the doctor reads it only with
// a no, and the field says so.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { DateInput } from '@/kit/forms/date-input';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { FeeOfferStep, FeeOfferThread } from '@/types/doctors-pages';
import { AmountSheet } from './amount-sheet';
import type { FeeBounds, StartDays } from './fee-words';

type Step = 'accept' | 'counter' | 'decline' | 'withdraw';

/** The step that waits for an answer, wherever it stands. */
export function openStep(threads: FeeOfferThread[]): FeeOfferStep | null {
    return (
        threads
            .flatMap((thread) => thread.steps)
            .find((step) => step.status === 'open') ?? null
    );
}

export function OfferAnswer({
    reader,
    open,
    answerUrl,
    withdrawUrl,
    canAccept,
    canCounter,
    bounds,
    days,
    run,
}: {
    reader: 'doctor' | 'admin';
    open: FeeOfferStep;
    answerUrl: string | null;
    withdrawUrl: string | null;
    /** Only an approved doctor can have a price. */
    canAccept: boolean;
    canCounter: boolean;
    bounds: FeeBounds;
    /** The days staff may let a price start on. */
    days?: StartDays;
    run: RunAction;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [step, setStep] = useState<Step | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [words, setWords] = useState('');
    const [start, setStart] = useState<string | null>(null);
    const [startError, setStartError] = useState<string>();
    const amount = format.money(open.feeTaka);
    const isStaff = reader === 'admin';

    const choose = (next: Step) => {
        setErrors({});
        setWords('');
        setStart(null);
        setStartError(undefined);
        setStep(next);
    };

    const send = (reason?: string) => {
        if (startError !== undefined) {
            return;
        }

        const isBack = step === 'withdraw';
        const url = isBack ? withdrawUrl : answerUrl;

        if (url === null) {
            return;
        }

        const typed = isStaff ? reason : words.trim() || undefined;
        setBusy(true);
        run(
            {
                method: isBack ? 'delete' : 'post',
                url,
                data: {
                    ...(isBack ? {} : { answer: step }),
                    ...(step === 'accept' && start !== null
                        ? { applies_from: start }
                        : {}),
                    ...(typed === undefined ? {} : { reason: typed }),
                },
            },
            {
                onSuccess: () => setStep(null),
                onError: (sent) => setErrors(sent as Record<string, string>),
                onFinish: () => setBusy(false),
            },
        );
    };

    const isAsking = step !== null && step !== 'counter';

    return (
        <div className="flex flex-col gap-2">
            {answerUrl === null ? null : (
                <>
                    <div className="flex flex-wrap gap-3">
                        <Button
                            disabled={!canAccept}
                            onClick={() => choose('accept')}
                        >
                            {t('fees.offers.accept', { amount })}
                        </Button>
                        {canCounter ? (
                            <Button
                                variant="secondary"
                                onClick={() => choose('counter')}
                            >
                                {t('fees.offers.counter')}
                            </Button>
                        ) : null}
                        <Button
                            variant="secondary"
                            onClick={() => choose('decline')}
                        >
                            {t('fees.offers.decline')}
                        </Button>
                    </div>
                    {canAccept ? null : (
                        <p className="text-small text-text-secondary">
                            {t(`fees.offers.after_approval.${reader}`)}
                        </p>
                    )}
                </>
            )}
            {withdrawUrl === null ? null : (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => choose('withdraw')}
                >
                    {t('fees.offers.withdraw')}
                </Button>
            )}
            {step === 'counter' && answerUrl !== null ? (
                <AmountSheet
                    title={t('fees.offers.counter')}
                    description={t('fees.offers.counter_text', { amount })}
                    submitLabel={t('fees.offers.send')}
                    bounds={bounds}
                    day={
                        isStaff && days
                            ? { name: 'applies_from', required: true, days }
                            : undefined
                    }
                    note={
                        isStaff
                            ? undefined
                            : {
                                  name: 'reason',
                                  label: t('fees.field.note_office'),
                                  hint: t('fees.field.note_office_hint'),
                              }
                    }
                    asksReason={isStaff}
                    data={{ answer: 'counter' }}
                    url={answerUrl}
                    run={run}
                    onClose={() => setStep(null)}
                />
            ) : null}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={(next) => {
                    if (!next) {
                        setStep(null);
                    }
                }}
                tone={step === 'accept' ? 'confirm' : 'danger'}
                title={
                    isAsking ? t(`fees.offers.${step}.title`, { amount }) : ''
                }
                description={
                    isAsking ? t(`fees.offers.${step}.text.${reader}`) : ''
                }
                confirmLabel={
                    isAsking
                        ? t(
                              step === 'accept'
                                  ? 'fees.offers.accept_now'
                                  : `fees.offers.${step}`,
                          )
                        : ''
                }
                busy={busy}
                reasonRequired={
                    isStaff
                        ? {
                              minLength: 1,
                              maxLength: 500,
                              label:
                                  step === 'decline'
                                      ? t('fees.field.reason_doctor')
                                      : undefined,
                          }
                        : undefined
                }
                onConfirm={send}
            >
                {isStaff && step === 'accept' && days ? (
                    <FormField
                        label={t('fees.field.day')}
                        hint={t('fees.field.day_hint_today')}
                        error={startError ?? errors.applies_from}
                        optional
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                min={days.first}
                                max={days.last}
                                today={days.first}
                                onValueChange={(result) => {
                                    setStart(result.value);
                                    setStartError(result.error);
                                }}
                            />
                        )}
                    </FormField>
                ) : null}
                {!isStaff && step === 'decline' ? (
                    <FormField
                        label={t('fees.field.note_office')}
                        hint={t('fees.field.note_office_hint')}
                        error={errors.reason}
                        optional
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={500}
                                value={words}
                                onChange={(event) =>
                                    setWords(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                <div aria-live="assertive">
                    <FieldError>
                        {errors.form ??
                            errors.fee_taka ??
                            errors.answer ??
                            (isStaff ? errors.reason : undefined)}
                    </FieldError>
                </div>
            </ConfirmDialog>
        </div>
    );
}
