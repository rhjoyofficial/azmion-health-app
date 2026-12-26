// How long a share lasts (plan-WP-18 decisions 39, 41 and 48): one of the lengths of the settings, or
// a day of the person's own, which ends at 11:59 pm in Dhaka. The same choice stands in the share
// form and in "Extend". The end is always said as a date and a time before anything is sent, and what
// is shown is what is sent: the moment itself, never the length, so a slow line gives an earlier end
// and never a later one. "Now" is always the time of the server (lib/server-clock.ts), never the
// clock of the device.
import { useEffect, useEffectEvent, useState } from 'react';
import { todayInDhaka } from '@/kit/forms/calendar';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useI18n } from '@/kit/i18n/i18n';
import type { ShareWindow } from '@/types/vault-pages';
import { useMoment } from './moment';

const MINUTE = 60 * 1000;
const HOUR = 60 * MINUTE;
const OWN_DAY = 'day';

/** 11:59 pm of a day in Dhaka (no summer time there). */
export function endOfDay(day: string): Date {
    return new Date(`${day}T23:59:00+06:00`);
}

/** Whether there is an end at all: a length, or a day that can be read. */
const isChosen = ({ choice, day }: ShareEnd) =>
    choice !== null && (choice !== OWN_DAY || day !== null);

export type ShareEnd = {
    /** The hours chosen, `day` for a day of their own, or null while nothing is chosen. */
    choice: string | null;
    /** `YYYY-MM-DD`; null while the box is empty or cannot be read. */
    day: string | null;
    dayProblem?: string;
};

export const noEnd: ShareEnd = { choice: null, day: null };

/** The moment that is meant, on the whole minute that is shown; null while no end is chosen. */
export function endOf({ choice, day }: ShareEnd, now: Date): Date | null {
    if (choice === null) {
        return null;
    }

    if (choice === OWN_DAY) {
        return day === null ? null : endOfDay(day);
    }

    const moment = now.getTime() + Number(choice) * HOUR;

    return new Date(moment - (moment % MINUTE));
}

/**
 * The end a form has: what was chosen, and the ONE moment (`endsAt`) that the form shows and sends. A length is counted anew once a
 * minute while somebody can see the page. While `held` (it is asked about, or on its way) the moment stays what was read.
 */
export function useShareEnd(clock: () => Date, held: boolean) {
    const [end, setEnd] = useState(noEnd);
    const [endsAt, setEndsAt] = useState<Date | null>(null);
    const [counted, setCounted] = useState({ clock, held });

    // A new time of the server, or free again after a refusal (adjusting state on a prop change, during render).
    if (counted.clock !== clock || counted.held !== held) {
        setCounted({ clock, held });

        if (!held) {
            setEndsAt(endOf(end, clock()));
        }
    }

    const count = useEffectEvent(() => {
        if (!document.hidden) {
            setEndsAt(endOf(end, clock()));
        }
    });

    useEffect(() => {
        if (held) {
            return;
        }

        const timer = window.setInterval(count, MINUTE);
        document.addEventListener('visibilitychange', count);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', count);
        };
    }, [clock, held]);

    return {
        end,
        endsAt,
        choose: (next: ShareEnd) => {
            setEnd(next);
            setEndsAt(endOf(next, clock()));
        },
    };
}

/** The choices that end after `after`: the lengths, and the first and last day that fit. */
export function endChoices(
    { presetHours, maxHours }: ShareWindow,
    after: Date,
    now: Date,
) {
    const moved = (moment: Date, hours: number) =>
        new Date(moment.getTime() + hours * HOUR);
    const last = moved(now, maxHours);
    const lastDay = todayInDhaka(last);
    const firstDay = todayInDhaka(after);
    const min =
        endOfDay(firstDay) > after ? firstDay : todayInDhaka(moved(after, 24));
    const max =
        endOfDay(lastDay) <= last ? lastDay : todayInDhaka(moved(last, -24));

    return {
        hours: presetHours.filter((hours) => moved(now, hours) > after),
        days: min <= max ? { min, max } : null,
    };
}

/** Where a line of the error summary leads: the box of the own day once it is there, else the choices. */
export const shareEndId = ({ choice }: ShareEnd) =>
    choice === OWN_DAY ? 'share-end-day' : 'share-end';

export function ShareEndField({
    shareWindow,
    clock,
    after,
    value,
    endsAt,
    onChange,
    error,
}: {
    shareWindow: ShareWindow;
    /** The time of the server. */
    clock: () => Date;
    /** The end must be later than this: an hour from now, or the end a share has already. */
    after: Date;
    value: ShareEnd;
    /** The moment of `useShareEnd`, which is what the form sends. */
    endsAt: Date | null;
    onChange: (value: ShareEnd) => void;
    error?: string;
}) {
    const { t } = useI18n();
    const moment = useMoment();
    // The choices stay as they were when the form was opened, not one by one while it is read.
    const [{ hours, days }] = useState(() =>
        endChoices(shareWindow, after, clock()),
    );

    return (
        <div
            id="share-end"
            tabIndex={-1}
            className="flex flex-col gap-3 outline-none"
        >
            <RadioGroup
                label={t('vault_pages.end.label')}
                required
                error={value.choice === OWN_DAY ? undefined : error}
                value={value.choice}
                onChange={(choice) => onChange({ ...value, choice })}
                options={[
                    ...hours.map((length) => ({
                        value: String(length),
                        label:
                            length > 24 && length % 24 === 0
                                ? t('vault_pages.end.days', {
                                      count: length / 24,
                                  })
                                : t('vault_pages.end.hours', { count: length }),
                    })),
                    ...(days
                        ? [
                              {
                                  value: OWN_DAY,
                                  label: t('vault_pages.end.own_day'),
                              },
                          ]
                        : []),
                ]}
            />
            {value.choice === OWN_DAY && days ? (
                <FormField
                    id="share-end-day"
                    label={t('vault_pages.end.day')}
                    error={error}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            value={value.day}
                            min={days.min}
                            max={days.max}
                            onValueChange={(result) =>
                                onChange({
                                    ...value,
                                    day: result.value,
                                    dayProblem: result.error,
                                })
                            }
                        />
                    )}
                </FormField>
            ) : null}
            <p role="status" className="text-body text-text-primary">
                {endsAt
                    ? t('vault_pages.end.ends', { date: moment(endsAt) })
                    : ''}
            </p>
        </div>
    );
}

/** Why the form cannot be sent yet, in words. */
export function useEndProblem(): (end: ShareEnd) => string | undefined {
    const { t } = useI18n();

    return (end) =>
        isChosen(end)
            ? undefined
            : end.choice === null
              ? t('vault_pages.end.missing')
              : (end.dayProblem ?? t('vault_pages.end.day_missing'));
}
