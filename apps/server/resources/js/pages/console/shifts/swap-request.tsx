// DC-18, the part below one own shift: ask a colleague to take the seat, or give it up.
// Owner: group E2 (plan-WP-11 decision 45). Rendered by console/shifts/index (E1) for each own shift.
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { dhakaDay, useShiftWords } from '@/kit/doctors/shift-parts';
import { NOTE_MAX } from '@/kit/doctors/swap-parts';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    OwnShift,
    OwnSwapRequest,
    ShiftsPageProps,
} from '@/types/doctors-pages';

const FIELDS = ['kind', 'to_doctor_id', 'note'];

export default function SwapRequest({
    shift,
    colleagues,
}: {
    shift: OwnShift;
    colleagues: ShiftsPageProps['colleagues'];
}) {
    const { t } = useI18n();
    const [isOpen, setIsOpen] = useState(false);

    return (
        <>
            {shift.swapRequest === null ? null : (
                <OwnRequest request={shift.swapRequest} />
            )}
            {shift.requestSwapUrl === null ? null : (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => setIsOpen(true)}
                >
                    {t('roster_swaps.my.ask')}
                </Button>
            )}
            {isOpen && shift.requestSwapUrl !== null ? (
                <AskSheet
                    shift={shift}
                    url={shift.requestSwapUrl}
                    colleagues={colleagues.filter(({ roles }) =>
                        roles.includes(shift.myRole),
                    )}
                    onClose={() => setIsOpen(false)}
                />
            ) : null}
        </>
    );
}

function OwnRequest({ request }: { request: OwnSwapRequest }) {
    const { t } = useI18n();
    const [isAsking, setIsAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const isAnswered =
        request.status === 'open' &&
        (request.colleagueAnswer === 'waiting' ||
            request.colleagueAnswer === 'accepted');
    const state = isAnswered ? request.colleagueAnswer : request.status;
    const close = () => setIsAsking(false);

    const withdraw = () => {
        if (request.withdrawUrl === null) {
            return;
        }

        setBusy(true);
        router.visit(request.withdrawUrl, {
            method: 'delete',
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onSuccess: close,
            onError: close,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="flex flex-col gap-1 border-t border-border-default pt-4 text-body text-text-primary">
            <p className="text-label">
                {t(`roster_swaps.kind.${request.kind}`)}
            </p>
            <p>
                {t(`roster_swaps.status.${state}`, {
                    name: request.colleagueName ?? '',
                })}
            </p>
            {request.decidedReason === null ? null : (
                <p className="break-words">
                    {t('roster_swaps.reason', {
                        reason: request.decidedReason,
                    })}
                </p>
            )}
            {request.note === null ? null : (
                <p className="break-words text-text-secondary">
                    {t('roster_swaps.note', { note: request.note })}
                </p>
            )}
            {request.withdrawUrl === null ? null : (
                <Button
                    variant="secondary"
                    size="sm"
                    className="mt-2 self-start"
                    onClick={() => setIsAsking(true)}
                >
                    {t('roster_swaps.my.withdraw')}
                </Button>
            )}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={setIsAsking}
                title={t('roster_swaps.my.withdraw_title')}
                description={t('roster_swaps.my.withdraw_body')}
                confirmLabel={t('roster_swaps.my.withdraw')}
                busy={busy}
                onConfirm={withdraw}
            />
        </div>
    );
}

function AskSheet({
    shift,
    url,
    colleagues,
    onClose,
}: {
    shift: OwnShift;
    url: string;
    /** Who holds the role of this seat. Whether they are free is only said for the one who is named. */
    colleagues: ShiftsPageProps['colleagues'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    const words = useShiftWords();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [kind, setKind] = useState<OwnSwapRequest['kind']>(
        colleagues.length === 0 ? 'give_up' : 'swap',
    );
    const [doctorId, setDoctorId] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const isSwap = kind === 'swap';
    const nobody = { value: '', label: t('roster_swaps.my.nobody') };
    const named = colleagues.map((doctor) => ({
        value: doctor.doctorId,
        label: doctor.name,
    }));

    const send = () => {
        setBusy(true);
        router.post(
            url,
            {
                kind,
                to_doctor_id: doctorId || null,
                note: note.trim() || null,
            },
            {
                preserveScroll: true,
                preserveState: keepUnlessStale,
                onSuccess: onClose,
                onError: (found) => {
                    if (
                        !Object.keys(found).every((key) => FIELDS.includes(key))
                    ) {
                        onClose();
                    }
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => (open || busy ? undefined : onClose())}
            title={t('roster_swaps.my.title')}
            description={`${words.day(dhakaDay(shift.shift.startsAt))}, ${words.time(shift.shift)}`}
            footer={
                <Button
                    block
                    loading={busy}
                    disabled={isSwap && doctorId === ''}
                    onClick={send}
                >
                    {t('roster_swaps.my.send')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                <p className="text-body text-text-secondary">
                    {t('roster_swaps.my.intro')}
                </p>
                <RadioGroup<OwnSwapRequest['kind']>
                    label={t('roster_swaps.my.kind')}
                    value={kind}
                    onChange={setKind}
                    error={errors.kind}
                    options={(['swap', 'give_up'] as const).map((value) => ({
                        value,
                        label: t(`roster_swaps.kind.${value}`),
                    }))}
                />
                <FormField
                    label={t('roster_swaps.my.colleague')}
                    hint={
                        named.length === 0
                            ? t('roster_swaps.my.no_choice')
                            : isSwap
                              ? undefined
                              : t('roster_swaps.my.colleague_hint')
                    }
                    error={errors.to_doctor_id}
                    required={isSwap}
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={doctorId}
                            placeholder={isSwap ? undefined : false}
                            onChange={(event) =>
                                setDoctorId(event.target.value)
                            }
                            options={isSwap ? named : [nobody, ...named]}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('roster_swaps.my.note')}
                    hint={t('roster_swaps.my.note_hint')}
                    error={errors.note}
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={2}
                            maxLength={NOTE_MAX}
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
        </Sheet>
    );
}
