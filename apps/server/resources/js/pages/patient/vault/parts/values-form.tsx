// One to ten numbers of one report or one measurement at home (plan-WP-18 decisions 25 and 26). A number goes to the server as it was
// typed: the server alone decides whether it can be, and its refusal says that nothing was saved and what to do. All or none are saved.
import { useState } from 'react';
import { useBusy, usePlainRun, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { DateInput } from '@/kit/forms/date-input';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { TimeInput } from '@/kit/forms/time-input';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { ValueKind, ValuesForm as Form } from '@/types/vault-pages';

type Typed = { number: string; low: string; high: string };

const NOTHING: Typed = { number: '', low: '', high: '' };
const NUMBER_MAX = 20;
const DAY_ID = 'value-day';
const TIME_ID = 'value-time';
const boxId = (kind: ValueKind) => `value-${kind.id}`;
/** With the digits of the reader's own keyboard; everything else stays as it was typed. */
const asTyped = (text: string) => applyDigits(text.trim(), 'latin');

export function ValuesForm({ form }: { form: Form }) {
    const { t } = useI18n();
    const errors: Record<string, string | undefined> = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    const [today, now] = form.now.split('T') as [string, string];
    const firstDay = form.paper?.occurredOn ?? today;
    const [day, setDay] = useState<string | null>(firstDay);
    // The hour of an older report is not known, and a made-up one would stand beside the value for ever: it is asked.
    const [time, setTime] = useState<string | null>(
        firstDay === today ? now : null,
    );
    const [typed, setTyped] = useState<Record<string, Typed>>({});
    const [sent, setSent] = useState<string[]>([]);
    const [presses, setPresses] = useState(0);
    /** The words of the server when the lower pressure is not below the upper one: nothing is saved until the reader has answered. */
    const [question, setQuestion] = useState<string | null>(null);
    const [problems, setProblems] = useState<Record<string, string>>({});
    const filled = form.kinds.filter(
        (kind) => (typed[kind.id]?.number ?? '').trim() !== '',
    );
    const change = (kind: ValueKind, part: Partial<Typed>) =>
        setTyped((before) => ({
            ...before,
            [kind.id]: { ...NOTHING, ...before[kind.id], ...part },
        }));

    /** The words of the server about one number: it names the place in the list that was sent. */
    const refusalOf = (kind: ValueKind): string | undefined => {
        const place = sent.indexOf(kind.id);

        return place === -1
            ? undefined
            : Object.entries(errors).find(
                  ([field]) =>
                      field.startsWith(`values.${place}.`) &&
                      !field.endsWith('.observed_at'),
              )?.[1];
    };
    const timeRefusal = Object.entries(errors).find(([field]) =>
        /^values\.\d+\.observed_at$/.test(field),
    )?.[1];
    const shown: Record<string, string | undefined> = {
        nothing: problems.nothing ?? errors.values,
        paper: errors.vault_item_id,
        day: problems.day,
        time: problems.time ?? timeRefusal,
        ...Object.fromEntries(
            form.kinds.map((kind) => [boxId(kind), refusalOf(kind)]),
        ),
    };

    const save = (isPressureRight = false) => {
        const missing: Record<string, string> = {
            ...(filled.length === 0
                ? { nothing: t('vault_values.form.nothing') }
                : {}),
            ...(filled.length > form.maxValues
                ? {
                      nothing: t('vault_values.form.too_many', {
                          max: form.maxValues,
                      }),
                  }
                : {}),
            ...(day === null
                ? { day: t('vault_values.form.time_missing') }
                : {}),
            ...(time === null
                ? { time: t('vault_values.form.time_missing') }
                : {}),
        };
        setProblems(missing);
        setPresses((count) => count + 1);

        if (busy || Object.keys(missing).length > 0) {
            return;
        }

        setSent(filled.map(({ id }) => id));
        send(
            {
                method: 'post',
                url: form.saveUrl,
                data: {
                    source: form.source,
                    vault_item_id: form.paper?.id ?? null,
                    values: filled.map(({ id }) => {
                        const { number, low, high } = typed[id] ?? NOTHING;

                        return {
                            type_id: id,
                            number: asTyped(number),
                            observed_at: `${day}T${time}`,
                            ref_low: asTyped(low) || null,
                            ref_high: asTyped(high) || null,
                        };
                    }),
                    ...(isPressureRight ? { pressure_checked: true } : {}),
                },
            },
            // The page stays: the same numbers must not go out a second time.
            {
                onSuccess: () => {
                    setTyped({});
                    setQuestion(null);
                },
                onError: ({ pressure }) => setQuestion(pressure ?? null),
            },
        );
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <ErrorSummary
                errors={shown}
                fieldIds={{
                    nothing: form.kinds[0] ? boxId(form.kinds[0]) : null,
                    paper: null,
                    day: DAY_ID,
                    time: TIME_ID,
                }}
                focusKey={presses}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <FormField
                    id={DAY_ID}
                    label={t('vault_pages.values.day')}
                    error={shown.day}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            value={day}
                            max={today}
                            today={today}
                            onValueChange={({ value }) => setDay(value)}
                        />
                    )}
                </FormField>
                <FormField
                    id={TIME_ID}
                    label={t('vault_pages.values.time')}
                    hint={
                        form.paper === null
                            ? undefined
                            : t('vault_pages.values.time_hint')
                    }
                    error={shown.time}
                    required
                >
                    {(control) => (
                        <TimeInput
                            {...control}
                            value={time}
                            onValueChange={({ value }) => setTime(value)}
                        />
                    )}
                </FormField>
            </div>
            <p className="text-body text-text-secondary">
                {t('vault_pages.values.form_hint')}
            </p>
            <ul className="flex flex-col gap-5">
                {form.kinds.map((kind) => {
                    const own = typed[kind.id] ?? NOTHING;

                    return (
                        <li key={kind.id} className="flex flex-col gap-3">
                            <FormField
                                id={boxId(kind)}
                                label={t('vault_pages.values.box', {
                                    name: kind.name,
                                    unit: kind.unit,
                                })}
                                hint={
                                    kind.otherUnit === null
                                        ? undefined
                                        : t('vault_pages.values.other_unit', {
                                              unit: kind.otherUnit,
                                          })
                                }
                                error={shown[boxId(kind)]}
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        inputMode="decimal"
                                        autoComplete="off"
                                        maxLength={NUMBER_MAX}
                                        value={own.number}
                                        onChange={(event) =>
                                            change(kind, {
                                                number: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            {form.source === 'report' &&
                            own.number.trim() !== '' ? (
                                <div className="grid gap-3 sm:grid-cols-2">
                                    {(['low', 'high'] as const).map((end) => (
                                        <FormField
                                            key={end}
                                            label={t(
                                                `vault_pages.values.${end}`,
                                            )}
                                            optional
                                        >
                                            {(control) => (
                                                <TextInput
                                                    {...control}
                                                    inputMode="decimal"
                                                    autoComplete="off"
                                                    maxLength={NUMBER_MAX}
                                                    value={own[end]}
                                                    onChange={(event) =>
                                                        change(kind, {
                                                            [end]: event.target
                                                                .value,
                                                        })
                                                    }
                                                />
                                            )}
                                        </FormField>
                                    ))}
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <Button type="submit" block loading={busy} className={wrapButton}>
                {t('vault_pages.values.save')}
            </Button>
            <ConfirmDialog
                open={question !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setQuestion(null);
                    }
                }}
                title={t('vault_values.form.mixed_up')}
                description={question}
                cancelLabel={t('vault_values.form.look_again')}
                confirmLabel={t('vault_values.form.is_right')}
                busy={busy}
                onConfirm={() => save(true)}
            />
        </form>
    );
}
