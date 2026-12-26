// ExceptionSheet: the form of one entry outside the weekly plan: days off, a break, extra hours, and for staff a blocked
// time. Days and times are of Dhaka and go to the server as typed ("2027-01-17 09:00"); the server turns them into moments.
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { isoToDisplay, parseDate } from '@/kit/forms/parse';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { TimeInput } from '@/kit/forms/time-input';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    ConsultMode,
    IsoDay,
    PlanException,
    SpecialityChoice,
} from '@/types/doctors-pages';

import { ModeField } from './mode-field';
import { MINUTE_CHOICES, addDays, clockText, nextMark } from './plan';
import { SpecialityField } from './speciality-field';

type Kind = PlanException['kind'];

/** The fields this form has a place for; words on any other field stand at the top. */
const FIELDS = [
    'kind',
    'starts_at',
    'ends_at',
    'slot_minutes',
    'modes',
    'speciality_id',
    'note',
    'reason',
];

export function ExceptionSheet({
    firstDay,
    defaultMinutes,
    specialities,
    isStaff,
    busy,
    errors,
    onSend,
    onClose,
}: {
    /** Today in Dhaka. */
    firstDay: IsoDay;
    defaultMinutes: number;
    /** The main one first. */
    specialities: SpecialityChoice[];
    /** Staff may block a time and must give a reason. */
    isStaff: boolean;
    busy: boolean;
    /** What the server answered, by the name of the field. */
    errors: Record<string, string>;
    onSend: (body: Record<string, unknown>) => void;
    onClose: () => void;
}) {
    const { t, digits } = useI18n();
    const formId = useId();
    const [kind, setKind] = useState<Kind>(isStaff ? 'blocked' : 'leave');
    const [isWholeDays, setIsWholeDays] = useState(true);
    const [fromDay, setFromDay] = useState<IsoDay | null>(null);
    const [toDay, setToDay] = useState<IsoDay | null>(null);
    const [fromTime, setFromTime] = useState<string | null>(null);
    const [toTime, setToTime] = useState<string | null>(null);
    const [slotMinutes, setSlotMinutes] = useState(defaultMinutes);
    const [modes, setModes] = useState<ConsultMode[]>(['video', 'audio']);
    // Null is the main one, as in a block of the weekly plan.
    const [specialityId, setSpecialityId] = useState<string | null>(null);
    const [note, setNote] = useState('');
    const [reason, setReason] = useState('');
    const [missing, setMissing] = useState<Record<string, string>>({});
    // What stands in a box and can not be read, as the box itself says it. Nothing is sent while there is one: a last day
    // that is wrong is not a last day left empty.
    const [unread, setUnread] = useState<{
        first?: string;
        last?: string;
        start?: string;
        end?: string;
    }>({});

    // Days off and a blocked time may cover days; a break and extra hours are times of one day.
    const isLong = kind === 'leave' || kind === 'blocked';
    const isWhole = isLong && isWholeDays;
    const isExtra = kind === 'extra_hours';
    const said = { ...errors, ...missing };
    // Asked anew each time, because the first day may move after the last day was typed.
    const lastBeforeFirst =
        fromDay !== null && toDay !== null && toDay < fromDay
            ? t('forms.date.before_min', {
                  date: applyDigits(isoToDisplay(fromDay), digits),
              })
            : undefined;
    const lastProblem = unread.last ?? lastBeforeFirst;
    const isUnreadable =
        unread.first !== undefined ||
        (isLong && lastProblem !== undefined) ||
        (!isWhole && (unread.start ?? unread.end) !== undefined);
    const other = Object.entries(errors)
        .filter(([field, words]) => words !== '' && !FIELDS.includes(field))
        .map(([, words]) => words);

    /** The kind or "whole days" changes: a box that goes away takes what was wrong in it along. */
    const reshape = (nextKind: Kind, nextWholeDays: boolean) => {
        const willBeLong = nextKind === 'leave' || nextKind === 'blocked';
        const willBeWhole = willBeLong && nextWholeDays;
        setKind(nextKind);
        setIsWholeDays(nextWholeDays);
        setUnread({
            first: unread.first,
            last: willBeLong ? unread.last : undefined,
            start: willBeWhole ? undefined : unread.start,
            end: willBeWhole ? undefined : unread.end,
        });
    };

    const submit = () => {
        const found: Record<string, string> = {};
        const noTime = t('schedule.error.no_time', {
            time: clockText('09:00', digits),
        });
        const lastDay = isLong ? (toDay ?? fromDay) : fromDay;

        if (fromDay === null) {
            if (unread.first === undefined) {
                found.starts_at = t('schedule.error.no_date');
            }
        } else if (
            !isWhole &&
            fromTime === null &&
            unread.start === undefined
        ) {
            found.start_time = noTime;
        }

        if (!isWhole && toTime === null && unread.end === undefined) {
            found.ends_at = noTime;
        }

        if (isExtra && modes.length === 0) {
            found.modes = t('schedule.error.no_mode');
        }

        if (isStaff && reason.trim() === '') {
            found.reason = t('schedule.error.no_reason');
        }

        setMissing(found);

        if (
            isUnreadable ||
            Object.keys(found).length > 0 ||
            fromDay === null ||
            lastDay === null
        ) {
            return;
        }

        // The end is the first moment after it: midnight belongs to the day before.
        const endDay =
            isWhole || toTime === '00:00' ? addDays(lastDay, 1) : lastDay;

        // The server takes no start that has passed: the rest of today begins with the next mark of five minutes.
        const start = isWhole
            ? fromDay === firstDay
                ? nextMark()
                : `${fromDay} 00:00`
            : `${fromDay} ${fromTime}`;

        onSend({
            kind,
            starts_at: start,
            ends_at: `${endDay} ${isWhole ? '00:00' : toTime}`,
            note: note.trim() === '' ? null : note.trim(),
            ...(isExtra ? { slot_minutes: slotMinutes, modes } : {}),
            ...(isExtra && specialities.length > 1
                ? { speciality_id: specialityId }
                : {}),
            ...(isStaff ? { reason: reason.trim() } : {}),
        });
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && !busy) {
                    onClose();
                }
            }}
            title={t('schedule.exceptions.add_title')}
            footer={
                // Outside the part that scrolls, so a phone shows it at once.
                <div className="flex flex-col gap-2">
                    <Button type="submit" form={formId} block loading={busy}>
                        {t('schedule.exceptions.add_confirm')}
                    </Button>
                    <Button variant="ghost" block onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4 py-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    event.stopPropagation();

                    if (!busy) {
                        submit();
                    }
                }}
            >
                {/* Inside the part that scrolls: on a small screen with large text a long note above it leaves no room for the boxes. */}
                <p className="text-body text-text-secondary">
                    {t(
                        kind === 'leave' || kind === 'blocked'
                            ? isStaff
                                ? 'schedule.exceptions.add_out'
                                : 'schedule.exceptions.add_out_own'
                            : 'schedule.exceptions.add_description',
                    )}
                </p>
                {other.length > 0 ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('schedule.save.refused')}
                    >
                        {other.join(' ')}
                    </Alert>
                ) : null}
                <FormField
                    label={t('schedule.field.kind')}
                    hint={t(`schedule.kind.${kind}.hint`)}
                    error={said.kind}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={kind}
                            onChange={(event) =>
                                reshape(event.target.value as Kind, isWholeDays)
                            }
                            options={(isStaff
                                ? ([
                                      'blocked',
                                      'leave',
                                      'break',
                                      'extra_hours',
                                  ] as const)
                                : (['leave', 'break', 'extra_hours'] as const)
                            ).map((one) => ({
                                value: one,
                                label: t(`schedule.kind.${one}`),
                            }))}
                        />
                    )}
                </FormField>
                {isLong ? (
                    <Checkbox
                        label={t('schedule.exceptions.whole_days')}
                        checked={isWholeDays}
                        onCheckedChange={(checked) =>
                            reshape(kind, checked === true)
                        }
                    />
                ) : null}
                <FormField
                    label={
                        isLong
                            ? t('schedule.exceptions.first_day')
                            : t('schedule.exceptions.day')
                    }
                    hint={
                        isWhole
                            ? t('schedule.exceptions.today_hint')
                            : undefined
                    }
                    error={unread.first ?? said.starts_at}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            min={firstDay}
                            today={firstDay}
                            value={fromDay}
                            onValueChange={({ value, error }) => {
                                setFromDay(value);
                                setUnread({ ...unread, first: error });
                            }}
                        />
                    )}
                </FormField>
                {isWhole ? null : (
                    <FormField
                        label={t('schedule.field.start')}
                        error={unread.start ?? said.start_time}
                        required
                    >
                        {(control) => (
                            <TimeInput
                                {...control}
                                value={fromTime}
                                onValueChange={({ value, error }) => {
                                    setFromTime(value);
                                    setUnread({ ...unread, start: error });
                                }}
                            />
                        )}
                    </FormField>
                )}
                {isLong ? (
                    <FormField
                        label={t('schedule.exceptions.last_day')}
                        hint={t('schedule.exceptions.last_day_hint')}
                        error={
                            lastProblem ?? (isWhole ? said.ends_at : undefined)
                        }
                        optional
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                min={fromDay ?? firstDay}
                                today={firstDay}
                                value={toDay}
                                onValueChange={({ value, text, error }) => {
                                    // A real day before the first one stays a day: lastBeforeFirst speaks about it.
                                    const day = parseDate(text, {
                                        min: firstDay,
                                    });
                                    setToDay(day.ok ? day.iso : value);
                                    setUnread({
                                        ...unread,
                                        last: day.ok ? undefined : error,
                                    });
                                }}
                            />
                        )}
                    </FormField>
                ) : null}
                {isWhole ? null : (
                    <FormField
                        label={t('schedule.field.end')}
                        hint={t('schedule.block.end_hint', {
                            time: clockText('24:00', digits),
                        })}
                        error={unread.end ?? said.ends_at}
                        required
                    >
                        {(control) => (
                            <TimeInput
                                {...control}
                                value={toTime}
                                onValueChange={({ value, error }) => {
                                    setToTime(value);
                                    setUnread({ ...unread, end: error });
                                }}
                            />
                        )}
                    </FormField>
                )}
                {isExtra ? (
                    <>
                        <FormField
                            label={t('schedule.field.minutes')}
                            error={said.slot_minutes}
                            required
                        >
                            {(control) => (
                                <Select
                                    {...control}
                                    placeholder={false}
                                    value={String(slotMinutes)}
                                    onChange={(event) =>
                                        setSlotMinutes(
                                            Number(event.target.value),
                                        )
                                    }
                                    options={MINUTE_CHOICES.map((n) => ({
                                        value: String(n),
                                        label: t('schedule.block.minutes', {
                                            n,
                                        }),
                                    }))}
                                />
                            )}
                        </FormField>
                        <ModeField
                            modes={modes}
                            onChange={setModes}
                            error={said.modes}
                        />
                    </>
                ) : null}
                {isExtra ? (
                    <SpecialityField
                        specialities={specialities}
                        value={specialityId}
                        onChange={setSpecialityId}
                        error={said.speciality_id}
                    />
                ) : null}
                <FormField
                    label={t('schedule.field.note')}
                    hint={
                        isStaff
                            ? t('schedule.exceptions.note_hint_staff')
                            : t('schedule.exceptions.note_hint_doctor')
                    }
                    error={said.note}
                    optional
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={2}
                            maxLength={300}
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    )}
                </FormField>
                {isStaff ? (
                    <FormField
                        label={t('schedule.field.reason')}
                        hint={t('schedule.exceptions.reason_hint')}
                        error={said.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={500}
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
