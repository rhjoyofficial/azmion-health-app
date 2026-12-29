// The one form of every page about fees (plan-WP-11 decisions 26 to 30): an amount in whole taka and
// what belongs to it. It sets a fee, makes an offer and answers one with another amount; the caller
// says which fields there are. The bounds are shown before anything is typed and the server checks
// them again. The sheet stays open below the dialog of the second step, so a cancelled step or a
// refusal never loses what was typed.
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsultMode, FeeKind } from '@/types/doctors-pages';
import { useFeeWords } from './fee-words';
import type { FeeBounds, StartDays } from './fee-words';

const LONGEST = 500;

export type AmountSheetProps = {
    title: string;
    description: string;
    submitLabel: string;
    bounds: FeeBounds;
    /** The kinds of consult to choose from; left out when the kind is fixed. */
    kinds?: readonly FeeKind[];
    /** The ways to choose from; left out when the way is fixed. */
    modes?: readonly ConsultMode[];
    /** The day it starts, under the name the server reads. An optional day left empty means today. */
    day?: {
        name: 'starts_on' | 'applies_from';
        required: boolean;
        days: StartDays;
    };
    /** Words for the other side, never required. */
    note?: { name: 'note' | 'reason'; label: string; hint: string };
    /** Staff say why; the reason goes to the audit log. */
    asksReason: boolean;
    /** Sent along with the fields. */
    data?: Record<string, unknown>;
    url: string;
    run: RunAction;
    onClose: () => void;
};

/** Mount it to open it: a new form starts empty. */
export function AmountSheet({
    title,
    description,
    submitLabel,
    bounds,
    kinds,
    modes,
    day,
    note,
    asksReason,
    data,
    url,
    run,
    onClose,
}: AmountSheetProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { kindOf, modeOf } = useFeeWords();
    const formId = useId();
    const [kind, setKind] = useState(kinds?.[0] ?? '');
    const [mode, setMode] = useState(modes?.[0] ?? '');
    const [taka, setTaka] = useState<number | null>(null);
    const [amountError, setAmountError] = useState<string>();
    const [start, setStart] = useState<string | null>(null);
    const [startError, setStartError] = useState<string>();
    const [words, setWords] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const isReady =
        taka !== null &&
        amountError === undefined &&
        startError === undefined &&
        (!day?.required || start !== null) &&
        (!asksReason || reason.trim() !== '');

    const submit = () => {
        if (!isReady || busy) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url,
                data: {
                    ...data,
                    ...(kinds ? { booking_kind: kind } : {}),
                    ...(modes ? { mode } : {}),
                    fee_taka: taka,
                    ...(day && start !== null ? { [day.name]: start } : {}),
                    ...(note && words.trim() !== ''
                        ? { [note.name]: words.trim() }
                        : {}),
                    ...(asksReason ? { reason: reason.trim() } : {}),
                },
            },
            {
                onSuccess: onClose,
                onError: (sent) => setErrors(sent as Record<string, string>),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            title={title}
            description={description}
            // Save stays in view while a long form scrolls on a phone.
            footer={
                <div className="flex flex-wrap gap-3">
                    <Button
                        type="submit"
                        form={formId}
                        loading={busy}
                        disabled={!isReady}
                    >
                        {submitLabel}
                    </Button>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                {errors.form ? (
                    <Alert tone="danger" title={errors.form} announce />
                ) : null}
                {kinds ? (
                    <FormField
                        label={t('fees.field.kind')}
                        error={errors.booking_kind}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={kind}
                                onChange={(event) =>
                                    setKind(event.target.value as FeeKind)
                                }
                                options={kinds.map((value) => ({
                                    value,
                                    label: kindOf(value),
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                {modes ? (
                    <FormField
                        label={t('fees.field.mode')}
                        error={errors.mode}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={mode}
                                onChange={(event) =>
                                    setMode(event.target.value as ConsultMode)
                                }
                                options={modes.map((value) => ({
                                    value,
                                    label: modeOf(value),
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                <FormField
                    label={t('fees.field.amount')}
                    hint={t('fees.field.amount_hint', {
                        min: format.money(bounds.minTaka),
                        max: format.money(bounds.maxTaka),
                    })}
                    error={amountError ?? errors.fee_taka}
                    required
                >
                    {(control) => (
                        <MoneyInput
                            {...control}
                            min={bounds.minTaka}
                            max={bounds.maxTaka}
                            onValueChange={(result) => {
                                setTaka(result.value);
                                setAmountError(result.error);
                            }}
                        />
                    )}
                </FormField>
                {day ? (
                    <FormField
                        label={t('fees.field.day')}
                        hint={t(
                            day.required
                                ? 'fees.field.day_hint'
                                : 'fees.field.day_hint_today',
                        )}
                        error={startError ?? errors[day.name]}
                        required={day.required}
                        optional={!day.required}
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                min={day.days.first}
                                max={day.days.last}
                                today={day.days.first}
                                onValueChange={(result) => {
                                    setStart(result.value);
                                    setStartError(result.error);
                                }}
                            />
                        )}
                    </FormField>
                ) : null}
                {note ? (
                    <FormField
                        label={note.label}
                        hint={note.hint}
                        error={errors[note.name]}
                        optional
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={LONGEST}
                                value={words}
                                onChange={(event) =>
                                    setWords(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                {asksReason ? (
                    <FormField
                        label={t('admin_common.reason.label')}
                        hint={t('admin_common.reason.hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={LONGEST}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
            </form>
        </Sheet>
    );
}
