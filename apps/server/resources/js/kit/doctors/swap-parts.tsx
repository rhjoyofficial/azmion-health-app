// The open swap requests as those who decide read them (plan-WP-11 decision 45, group E2): the
// supervisor of the shift on DC-18, operations on AD-14. A yes needs a doctor for the seat, so an
// open request asks for one here; a no always needs a reason, and the form says who reads it.
import { router, usePage } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { ShiftDoctorChoice, SwapDecisionRow } from '@/types/doctors-pages';
import { dhakaDay, useShiftWords } from './shift-parts';

export const NOTE_MAX = 500;

export function SwapDecisions({
    rows,
    choices,
    needsReason,
}: {
    rows: SwapDecisionRow[];
    choices: ShiftDoctorChoice[];
    /** Operations write a reason for a yes too, as for every change of the roster. */
    needsReason: boolean;
}) {
    const { t } = useI18n();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [open, setOpen] = useState<{
        step: 'approve' | 'decline';
        row: SwapDecisionRow;
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const close = () => setOpen(null);
    // The reason of a no is asked in a dialog that has no place for an error.
    const shown =
        open?.step === 'approve'
            ? [
                  ...(open.row.needsColleague ? ['doctor_id'] : []),
                  ...(needsReason ? ['reason'] : []),
              ]
            : [];

    const send = (doctorId: string | null, reason: string | null) => {
        if (!open?.row.decideUrl) {
            return;
        }

        setBusy(true);
        router.post(
            open.row.decideUrl,
            {
                decision: open.step,
                doctor_id: doctorId,
                reason,
                version: open.row.version,
            },
            {
                preserveScroll: true,
                preserveState: keepUnlessStale,
                onSuccess: close,
                // The form stays open for the fields it shows; everything else is told on the page.
                onError: (found) => {
                    if (
                        !Object.keys(found).every((key) => shown.includes(key))
                    ) {
                        close();
                    }
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <ul className="flex flex-col gap-3">
                {rows.map((row) => (
                    <li key={row.id}>
                        <DecisionCard
                            row={row}
                            onStep={(step) => setOpen({ step, row })}
                        />
                    </li>
                ))}
            </ul>
            {open?.step === 'approve' ? (
                <ApproveSheet
                    row={open.row}
                    choices={choices}
                    needsReason={needsReason}
                    busy={busy}
                    errors={errors}
                    onClose={close}
                    onSend={send}
                />
            ) : null}
            <ConfirmDialog
                open={open?.step === 'decline'}
                onOpenChange={(isOpen) => (isOpen ? undefined : close())}
                tone="danger"
                title={t('roster_swaps.decide.decline_title')}
                description={t('roster_swaps.decide.decline_body', {
                    name: open?.row.requesterName ?? '',
                })}
                confirmLabel={t('roster_swaps.decide.decline')}
                busy={busy}
                reasonRequired={{ minLength: 1, maxLength: NOTE_MAX }}
                onConfirm={(reason) => send(null, reason ?? null)}
            />
        </>
    );
}

function DecisionCard({
    row,
    onStep,
}: {
    row: SwapDecisionRow;
    onStep: (step: 'approve' | 'decline') => void;
}) {
    const { t } = useI18n();
    const words = useShiftWords();
    const format = useFormat();
    const colleague = row.colleagueName ?? '';
    const isWaiting = row.colleagueAnswer === 'waiting';

    return (
        <AdminCard
            headingLevel={3}
            title={
                row.colleagueName === null
                    ? t('roster_swaps.decide.from', { name: row.requesterName })
                    : t('roster_swaps.decide.from_to', {
                          name: row.requesterName,
                          colleague,
                      })
            }
            description={`${words.day(dhakaDay(row.shift.startsAt))} · ${words.time(row.shift)} · ${words.kind(row.shift)}`}
        >
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p>
                    {t('roster_swaps.role', {
                        role: t(`roster.role.${row.role}`),
                    })}
                </p>
                {row.note === null ? null : (
                    <p className="break-words">
                        {t('roster_swaps.note', { note: row.note })}
                    </p>
                )}
                <p className="text-text-secondary">
                    {row.needsColleague
                        ? t('roster_swaps.decide.nobody')
                        : t(
                              `roster_swaps.decide.${isWaiting ? 'waiting' : 'accepted'}`,
                              { name: colleague },
                          )}
                </p>
                <p className="text-small text-text-secondary">
                    {t('roster_swaps.decide.asked_at', {
                        at: format.dateTime(row.requestedAt),
                    })}
                </p>
                {row.decideUrl === null && !isWaiting ? (
                    <p>{t('roster_swaps.decide.own')}</p>
                ) : null}
            </div>
            {row.decideUrl === null ? null : (
                <div className="flex flex-wrap gap-2">
                    {(
                        [
                            ['approve', 'primary', Check],
                            ['decline', 'secondary', X],
                        ] as const
                    ).map(([step, variant, icon]) => (
                        <Button
                            key={step}
                            variant={variant}
                            icon={icon}
                            aria-label={t(`roster_swaps.decide.${step}_of`, {
                                name: row.requesterName,
                            })}
                            onClick={() => onStep(step)}
                        >
                            {t(`roster_swaps.decide.${step}`)}
                        </Button>
                    ))}
                </div>
            )}
        </AdminCard>
    );
}

function ApproveSheet({
    row,
    choices,
    needsReason,
    busy,
    errors,
    onClose,
    onSend,
}: {
    row: SwapDecisionRow;
    choices: ShiftDoctorChoice[];
    needsReason: boolean;
    busy: boolean;
    errors: Record<string, string>;
    onClose: () => void;
    onSend: (doctorId: string | null, reason: string | null) => void;
}) {
    const { t } = useI18n();
    const [doctorId, setDoctorId] = useState('');
    const [reason, setReason] = useState('');
    const options = choices.filter(
        ({ doctorId: id, roles }) =>
            roles.includes(row.role) && id !== row.requesterDoctorId,
    );
    const isReady =
        (!row.needsColleague || doctorId !== '') &&
        (!needsReason || reason.trim() !== '');

    return (
        <Sheet
            open
            onOpenChange={(open) => (open || busy ? undefined : onClose())}
            title={t('roster_swaps.decide.approve_title')}
            description={t('roster_swaps.decide.approve_body')}
            footer={
                <Button
                    block
                    loading={busy}
                    disabled={!isReady}
                    onClick={() =>
                        onSend(
                            row.needsColleague ? doctorId : null,
                            reason.trim() || null,
                        )
                    }
                >
                    {t('roster_swaps.decide.approve')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                {row.needsColleague ? (
                    <FormField
                        label={t('roster_swaps.decide.doctor')}
                        hint={
                            options.length === 0
                                ? t('roster.field.no_choice')
                                : undefined
                        }
                        error={errors.doctor_id}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={doctorId}
                                onChange={(event) =>
                                    setDoctorId(event.target.value)
                                }
                                options={options.map((doctor) => ({
                                    value: doctor.doctorId,
                                    label: doctor.name,
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                {needsReason ? (
                    <FormField
                        label={t('roster_swaps.decide.reason')}
                        hint={t('roster_swaps.decide.reason_hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={NOTE_MAX}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
            </div>
        </Sheet>
    );
}
