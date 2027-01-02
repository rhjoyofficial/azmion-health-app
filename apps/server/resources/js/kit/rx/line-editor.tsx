// How one medicine is taken (plan-WP-17 decisions 5 and 6). The doctor taps the times of the day and the amounts; words and pictures are
// made by the server from these fields. The line gets into the prescription only when it is whole, so that one empty field does not
// keep the rest of the draft from being saved.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RxFood,
    RxKind,
    RxLine,
    RxPaper,
    RxRoute,
    RxUnit,
} from '@/types/prescriptions-pages';
import {
    LIMITS,
    ROUTES,
    cleaned,
    daysPerStep,
    hasMarks,
    missingIn,
    outsideIn,
    readAmount,
    readWhole,
} from './new-line';
import { without } from './without';

const FOOD: RxFood[] = ['before_food', 'after_food', 'with_food', 'bedtime'];
const WEEK_DAYS = [6, 7, 1, 2, 3, 4, 5];

type Span = 'days' | 'weeks' | 'months';
const DAYS_OF: Record<Span, number> = { days: 1, weeks: 7, months: 30 };

/** How the number of days was asked: 28 days of a weekly medicine are four weeks. */
function spanOf(line: RxLine): Span {
    return ({ 1: 'days', 7: 'weeks', 30: 'months' } as const)[
        daysPerStep(line.kind)
    ];
}

export function LineEditor({
    line: first,
    before,
    kinds,
    units,
    papers,
    weightKg,
    onDone,
    onCancel,
}: {
    line: RxLine;
    /** The lines this one could continue: "2 tablets for 5 days, then 1 tablet". */
    before: RxLine[];
    kinds: RxKind[];
    units: RxUnit[];
    papers: RxPaper[];
    /** Of a child: it stands beside the amount. The app works out no dose. */
    weightKg: string | null;
    onDone: (line: RxLine) => void;
    onCancel: () => void;
}) {
    const { t } = useI18n();
    const [line, setLine] = useState(first);
    const [span, setSpan] = useState<Span>(() => spanOf(first));
    const [length, setLength] = useState(() =>
        first.days === null ? '' : String(first.days / DAYS_OF[spanOf(first)]),
    );
    // What is typed and cannot be read as a number: it must not be taken for an empty field.
    const [unread, setUnread] = useState<Partial<Record<keyof RxLine, string>>>(
        {},
    );
    const [isAsked, setAsked] = useState(false);
    const missing = missingIn(line);
    const outside = outsideIn(line);
    const isWrong =
        outside.size > 0 || Object.keys({ ...missing, ...unread }).length > 0;
    const errorOf = (field: keyof RxLine) => {
        if (outside.has(field)) {
            const [min, max] = LIMITS[field]!;
            const unit = field === 'days' ? DAYS_OF[span] : 1;

            return t('rx_page.need.between', {
                min,
                max: Math.floor(max / unit),
            });
        }

        const problem = unread[field] ?? (isAsked ? missing[field] : undefined);

        return problem === undefined ? undefined : t(`rx_page.need.${problem}`);
    };
    const set = (part: Partial<RxLine>) =>
        setLine((now) => ({ ...now, ...part }));
    const read = <F extends keyof RxLine>(
        field: F,
        text: string,
        value: RxLine[F],
    ) => {
        setUnread((before) =>
            text.trim() !== '' && value === null
                ? { ...before, [field]: 'amount_unreadable' }
                : without(before, field),
        );
        set({ [field]: value } as Partial<RxLine>);
    };
    const setLong = (text: string, unit: Span) => {
        const number = readWhole(text);
        setLength(text);
        setSpan(unit);
        read('days', text, number === null ? null : number * DAYS_OF[unit]);
    };
    const steps = daysPerStep(line.kind);
    const spans: Span[] =
        steps === 7
            ? ['weeks']
            : steps === 30
              ? ['months']
              : ['days', 'weeks', 'months'];
    const marks = ['morning', 'noon', 'night'] as const;

    return (
        <div
            role="group"
            aria-label={t('rx_page.line.edit', { name: line.name })}
            className="flex flex-col gap-5 rounded-md border border-border-strong p-4"
        >
            <div>
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {line.contents.map((one) => one.name).join(' + ')}
                </p>
                <p className="text-body wrap-anywhere text-text-secondary">
                    {[line.name, line.strength].filter(Boolean).join(', ')}
                </p>
            </div>
            {before.length > 0 ? (
                <FormField
                    label={t('rx_page.line.continues')}
                    hint={t('rx_page.line.continues_hint')}
                    optional
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={line.continuesKey ?? ''}
                            onChange={(event) =>
                                set({
                                    continuesKey: event.target.value || null,
                                })
                            }
                            options={[
                                {
                                    value: '',
                                    label: t('rx_page.line.own_course'),
                                },
                                ...before.map((one) => ({
                                    value: one.key,
                                    label: t('rx_page.line.after', {
                                        name: one.name,
                                    }),
                                })),
                            ]}
                        />
                    )}
                </FormField>
            ) : null}
            <div className="grid gap-4 sm:grid-cols-3">
                <FormField label={t('rx_page.line.kind')} required>
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={line.kind}
                            onChange={(event) => {
                                const kind = event.target.value as RxKind;
                                const next = { ...line, kind, days: null };
                                setLine(next);
                                setSpan(spanOf(next));
                                setLength('');
                                setUnread({});
                            }}
                            options={kinds.map((value) => ({
                                value,
                                label: t(`rx_page.kind.${value}`),
                            }))}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('rx_page.line.unit')}
                    error={errorOf('unit')}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={line.unit ?? ''}
                            onChange={(event) =>
                                set({ unit: event.target.value as RxUnit })
                            }
                            options={units.map((value) => ({
                                value,
                                label: t(`rx_page.unit.${value}`),
                            }))}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('rx_page.line.route')}
                    error={errorOf('route')}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={line.route ?? ''}
                            onChange={(event) =>
                                set({ route: event.target.value as RxRoute })
                            }
                            options={ROUTES.map((value) => ({
                                value,
                                label: t(`rx_page.route.${value}`),
                            }))}
                        />
                    )}
                </FormField>
            </div>
            {weightKg === null ? null : (
                <p className="text-body-strong text-text-primary">
                    {t('rx_page.line.weight', { kg: weightKg })}
                </p>
            )}
            {hasMarks(line.kind) ? (
                <div className="grid grid-cols-3 gap-3">
                    {marks.map((field) => (
                        <NumberField
                            key={`${field}-${line.kind}`}
                            label={t(`rx_page.line.${field}`)}
                            value={line[field]}
                            error={errorOf(field)}
                            onRead={(text) =>
                                read(field, text, readAmount(text))
                            }
                        />
                    ))}
                </div>
            ) : (
                <NumberField
                    key={`amount-${line.kind}`}
                    label={t('rx_page.line.amount')}
                    value={line.amount}
                    error={errorOf('amount')}
                    onRead={(text) => read('amount', text, readAmount(text))}
                    required
                />
            )}
            {line.kind === 'every_days' ? (
                <NumberField
                    label={t('rx_page.line.step')}
                    hint={t('rx_page.line.step_hint')}
                    value={line.stepDays}
                    error={errorOf('stepDays')}
                    onRead={(text) => read('stepDays', text, readWhole(text))}
                    required
                />
            ) : null}
            {line.kind === 'weekly' ? (
                <fieldset className="flex flex-col gap-2">
                    <legend className="mb-1 text-label text-text-primary">
                        {t('rx_page.line.week_days')}
                    </legend>
                    <div className="flex flex-wrap gap-x-5 gap-y-2">
                        {WEEK_DAYS.map((day) => (
                            <Checkbox
                                key={day}
                                label={t(`rx_page.week_day.${day}`)}
                                checked={line.weekDays?.includes(day) ?? false}
                                onCheckedChange={(is) =>
                                    set({
                                        weekDays: [
                                            ...(line.weekDays ?? []).filter(
                                                (one) => one !== day,
                                            ),
                                            ...(is === true ? [day] : []),
                                        ].sort((a, b) => a - b),
                                    })
                                }
                            />
                        ))}
                    </div>
                    <FieldError>{errorOf('weekDays')}</FieldError>
                </fieldset>
            ) : null}
            {line.kind === 'monthly' ? (
                <NumberField
                    label={t('rx_page.line.month_day')}
                    hint={t('rx_page.line.month_day_hint')}
                    value={line.monthDay}
                    error={errorOf('monthDay')}
                    onRead={(text) => read('monthDay', text, readWhole(text))}
                    required
                />
            ) : null}
            {line.kind === 'as_needed' ? (
                <NumberField
                    label={t('rx_page.line.most')}
                    value={line.maxPerDay}
                    error={errorOf('maxPerDay')}
                    onRead={(text) => read('maxPerDay', text, readAmount(text))}
                    required
                />
            ) : null}
            {line.kind === 'every_hours' || line.kind === 'as_needed' ? (
                <NumberField
                    key={`hours-${line.kind}`}
                    label={t(
                        line.kind === 'every_hours'
                            ? 'rx_page.line.hours'
                            : 'rx_page.line.hours_between',
                    )}
                    value={line.everyHours}
                    error={errorOf('everyHours')}
                    onRead={(text) => read('everyHours', text, readWhole(text))}
                    required={line.kind === 'every_hours'}
                />
            ) : null}
            <div className="grid gap-4 sm:grid-cols-2">
                <FormField label={t('rx_page.line.food')} optional>
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={line.food ?? ''}
                            onChange={(event) =>
                                set({
                                    food: (event.target.value ||
                                        null) as RxFood | null,
                                })
                            }
                            options={[
                                {
                                    value: '',
                                    label: t('rx_page.food.any'),
                                },
                                ...FOOD.map((value) => ({
                                    value,
                                    label: t(`rx_page.food.${value}`),
                                })),
                            ]}
                        />
                    )}
                </FormField>
                {line.food === 'before_food' || line.food === 'after_food' ? (
                    <NumberField
                        label={t('rx_page.line.minutes')}
                        value={line.foodMinutes}
                        error={errorOf('foodMinutes')}
                        onRead={(text) =>
                            read('foodMinutes', text, readWhole(text))
                        }
                    />
                ) : null}
            </div>
            {line.kind === 'once' ? null : (
                <div className="flex flex-col gap-3">
                    <div className="grid grid-cols-2 gap-3">
                        <NumberField
                            // The tick below empties it, and another kind counts in another unit.
                            key={`${line.kind}-${line.untilNextVisit}`}
                            label={t('rx_page.line.how_long')}
                            value={line.untilNextVisit ? null : length || null}
                            disabled={line.untilNextVisit}
                            error={errorOf('days')}
                            onRead={(text) => setLong(text, span)}
                        />
                        <FormField label={t('rx_page.line.span')}>
                            {(control) => (
                                <Select
                                    {...control}
                                    placeholder={false}
                                    disabled={line.untilNextVisit}
                                    value={span}
                                    onChange={(event) =>
                                        setLong(
                                            length,
                                            event.target.value as Span,
                                        )
                                    }
                                    options={spans.map((value) => ({
                                        value,
                                        label: t(`rx_page.span.${value}`),
                                    }))}
                                />
                            )}
                        </FormField>
                    </div>
                    <Checkbox
                        label={t('rx_page.line.until_visit')}
                        hint={t('rx_page.line.until_visit_hint')}
                        checked={line.untilNextVisit}
                        onCheckedChange={(is) => {
                            setUnread((before) => without(before, 'days'));
                            setLength('');
                            set({ untilNextVisit: is === true, days: null });
                        }}
                    />
                </div>
            )}
            <FormField
                label={t('rx_page.line.own_words')}
                hint={t('rx_page.line.own_words_hint')}
                optional
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={300}
                        value={line.ownWords ?? ''}
                        onChange={(event) =>
                            set({
                                ownWords: event.target.value || null,
                                ownWordsAgree: false,
                            })
                        }
                    />
                )}
            </FormField>
            {line.ownWords === null ? null : (
                <Checkbox
                    label={t('rx_page.line.own_words_agree')}
                    error={errorOf('ownWordsAgree')}
                    checked={line.ownWordsAgree}
                    onCheckedChange={(is) =>
                        set({ ownWordsAgree: is === true })
                    }
                />
            )}
            {papers.length > 0 ? (
                <EarlierPaper line={line} papers={papers} onChange={set} />
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button
                    onClick={() =>
                        isWrong ? setAsked(true) : onDone(cleaned(line))
                    }
                >
                    {t('rx_page.line.done')}
                </Button>
                <Button variant="ghost" onClick={onCancel}>
                    {t('common.actions.cancel')}
                </Button>
            </div>
            {isAsked && isWrong ? (
                <p role="alert" className="text-body text-text-danger">
                    {t('rx_page.line.unfinished')}
                </p>
            ) : null}
        </div>
    );
}

/**
 * A number that keeps what was typed, also when nobody can read it as a number. Where the page itself takes the number away, the field
 * gets another `key`: otherwise it would go on showing what no longer counts.
 */
function NumberField({
    label,
    hint,
    value,
    error,
    onRead,
    required,
    disabled,
}: {
    label: string;
    hint?: string;
    value: string | number | null;
    error?: string;
    onRead: (text: string) => void;
    required?: boolean;
    disabled?: boolean;
}) {
    const [text, setText] = useState(value === null ? '' : String(value));

    return (
        <FormField
            label={label}
            hint={hint}
            error={error}
            required={required}
            disabled={disabled}
        >
            {(control) => (
                <TextInput
                    {...control}
                    inputMode="decimal"
                    autoComplete="off"
                    maxLength={6}
                    value={disabled ? '' : text}
                    onChange={(event) => {
                        setText(event.target.value);
                        onRead(event.target.value);
                    }}
                />
            )}
        </FormField>
    );
}

function EarlierPaper({
    line,
    papers,
    onChange,
}: {
    line: RxLine;
    papers: RxPaper[];
    onChange: (part: Partial<RxLine>) => void;
}) {
    const { t } = useI18n();
    const chosen = papers.find((one) => one.id === line.priorPaperId);

    return (
        <div className="flex flex-col gap-3">
            <FormField
                label={t('rx_page.line.paper')}
                hint={t('rx_page.line.paper_hint')}
                optional
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={line.priorPaperId ?? ''}
                        onChange={(event) =>
                            onChange({
                                priorPaperId: event.target.value || null,
                                priorPaperSeen: false,
                            })
                        }
                        options={[
                            { value: '', label: t('rx_page.line.no_paper') },
                            ...papers.map((one) => ({
                                value: one.id,
                                label: `${one.title}, ${one.on}`,
                            })),
                        ]}
                    />
                )}
            </FormField>
            {chosen === undefined ? null : (
                <>
                    <a
                        href={chosen.url}
                        target="_blank"
                        rel="noreferrer"
                        className="self-start text-label text-text-link underline underline-offset-4"
                    >
                        {t('rx_page.line.open_paper')}
                    </a>
                    <Checkbox
                        label={t('rx_page.line.paper_seen')}
                        checked={line.priorPaperSeen}
                        onCheckedChange={(is) =>
                            onChange({ priorPaperSeen: is === true })
                        }
                    />
                </>
            )}
        </div>
    );
}
