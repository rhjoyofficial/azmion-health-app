// Calendar month grid for DateInput (44:360 Kind=Date). Weeks start on Sunday (the Bangladesh work
// week, plan-WP-06 decision 25 ASSUMPTION). Month and day names come from the translation files,
// numbers follow the digits setting. Keyboard: arrows move a day or a week, Page Up / Page Down a
// month, Home / End the start or end of the week, Enter or Space choose (one Tab stop: the focused
// day). A plain table of buttons, not role="grid", so no interactive role sits on a table. Days outside min / max
// cannot be chosen.
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { toIsoDate } from './parse';

type Day = { year: number; month: number; day: number };

const dhakaDay = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Dhaka',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
});

/** Today's calendar day in Dhaka, "YYYY-MM-DD". */
export function todayInDhaka(now: Date = new Date()): string {
    const found: Record<string, string> = {};
    for (const part of dhakaDay.formatToParts(now)) {
        found[part.type] = part.value;
    }

    return `${found.year}-${found.month}-${found.day}`;
}

function fromIso(iso: string): Day {
    const [year, month, day] = iso.split('-').map(Number);

    return { year, month, day };
}

/** Calendar arithmetic in UTC, so no local time zone or daylight saving can shift a day. */
function addDays(iso: string, days: number): string {
    const { year, month, day } = fromIso(iso);
    const moved = new Date(Date.UTC(year, month - 1, day + days));

    return toIsoDate(
        moved.getUTCFullYear(),
        moved.getUTCMonth() + 1,
        moved.getUTCDate(),
    );
}

function addMonths(iso: string, months: number): string {
    const { year, month, day } = fromIso(iso);
    const first = new Date(Date.UTC(year, month - 1 + months, 1));
    const lastDay = new Date(
        Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0),
    ).getUTCDate();

    return toIsoDate(
        first.getUTCFullYear(),
        first.getUTCMonth() + 1,
        Math.min(day, lastDay),
    );
}

function weekday(iso: string): number {
    const { year, month, day } = fromIso(iso);

    return new Date(Date.UTC(year, month - 1, day)).getUTCDay();
}

/** The weeks of the month holding `iso`, Sunday first; null pads the first and last week. */
function weeksOf(iso: string): (string | null)[][] {
    const { year, month } = fromIso(iso);
    const first = toIsoDate(year, month, 1);
    const days = new Date(Date.UTC(year, month, 0)).getUTCDate();
    const cells: (string | null)[] = Array.from(
        { length: weekday(first) },
        () => null,
    );

    for (let day = 1; day <= days; day++) {
        cells.push(toIsoDate(year, month, day));
    }

    while (cells.length % 7 !== 0) {
        cells.push(null);
    }

    return Array.from({ length: cells.length / 7 }, (_, row) =>
        cells.slice(row * 7, row * 7 + 7),
    );
}

export function Calendar({
    value,
    onSelect,
    min,
    max,
    today: givenToday,
    focusOnMount = false,
    className,
}: {
    /** The chosen day, "YYYY-MM-DD". */
    value?: string | null;
    onSelect: (iso: string) => void;
    min?: string;
    max?: string;
    /** Defaults to today in Dhaka (tests pass a fixed day). */
    today?: string;
    /** Move focus to the chosen (or today's) day on mount, as when the popover opens. */
    focusOnMount?: boolean;
    className?: string;
}) {
    const { t, digits } = useI18n();
    const today = givenToday ?? todayInDhaka();
    const clamp = (iso: string) =>
        min !== undefined && iso < min
            ? min
            : max !== undefined && iso > max
              ? max
              : iso;
    const [focused, setFocused] = useState(() => clamp(value ?? today));
    const [moveFocus, setMoveFocus] = useState(focusOnMount);
    const grid = useRef<HTMLTableElement>(null);
    const { year, month } = fromIso(focused);
    const number = (n: number) => applyDigits(String(n), digits);
    const monthName = t(`forms.calendar.month.${month}`);
    const headingId = `calendar-${useId()}-heading`;
    const outside = (iso: string) =>
        (min !== undefined && iso < min) || (max !== undefined && iso > max);

    useEffect(() => {
        if (moveFocus) {
            grid.current
                ?.querySelector<HTMLButtonElement>(`[data-day="${focused}"]`)
                ?.focus();
        }
    }, [focused, moveFocus]);

    const go = (iso: string) => {
        setFocused(clamp(iso));
        setMoveFocus(true);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
        const moves: Record<string, () => string> = {
            ArrowLeft: () => addDays(focused, -1),
            ArrowRight: () => addDays(focused, 1),
            ArrowUp: () => addDays(focused, -7),
            ArrowDown: () => addDays(focused, 7),
            PageUp: () => addMonths(focused, -1),
            PageDown: () => addMonths(focused, 1),
            Home: () => addDays(focused, -weekday(focused)),
            End: () => addDays(focused, 6 - weekday(focused)),
        };
        const move = moves[event.key];

        if (move) {
            event.preventDefault();
            go(move());
        }
    };

    const dayLabel = (iso: string) => {
        const { day } = fromIso(iso);

        return t('forms.calendar.day_label', {
            weekday: t(`forms.calendar.weekday_long.${weekday(iso)}`),
            day: number(day),
            month: monthName,
            year: number(year),
        });
    };

    const monthStep = (step: number) => (
        <button
            type="button"
            aria-label={t(
                step < 0 ? 'forms.calendar.previous' : 'forms.calendar.next',
            )}
            onClick={() => {
                setFocused(clamp(addMonths(focused, step)));
                setMoveFocus(false);
            }}
            className="inline-flex size-touch items-center justify-center rounded-full text-icon-default hover:bg-surface-sunken"
        >
            <Icon icon={step < 0 ? ChevronLeft : ChevronRight} />
        </button>
    );

    return (
        <div className={cn('flex w-80 flex-col gap-2 p-3', className)}>
            <div className="flex items-center justify-between">
                {monthStep(-1)}
                <p
                    id={headingId}
                    aria-live="polite"
                    className="text-body-strong text-text-primary"
                >
                    {monthName} {number(year)}
                </p>
                {monthStep(1)}
            </div>
            <table
                ref={grid}
                aria-labelledby={headingId}
                className="w-full border-collapse"
            >
                <thead>
                    <tr>
                        {[0, 1, 2, 3, 4, 5, 6].map((day) => (
                            <th
                                key={day}
                                scope="col"
                                abbr={t(`forms.calendar.weekday_long.${day}`)}
                                className="pb-1 text-caption text-text-secondary"
                            >
                                {t(`forms.calendar.weekday.${day}`)}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {weeksOf(focused).map((week) => (
                        <tr key={week.find(Boolean)}>
                            {week.map((iso, index) =>
                                iso === null ? (
                                    <td key={`pad-${index}`} aria-hidden />
                                ) : (
                                    <td key={iso} className="p-0 text-center">
                                        <button
                                            type="button"
                                            data-day={iso}
                                            onKeyDown={onKeyDown}
                                            tabIndex={iso === focused ? 0 : -1}
                                            disabled={outside(iso)}
                                            aria-label={dayLabel(iso)}
                                            aria-pressed={iso === value}
                                            aria-current={
                                                iso === today
                                                    ? 'date'
                                                    : undefined
                                            }
                                            onClick={() => onSelect(iso)}
                                            onFocus={() => setFocused(iso)}
                                            className={cn(
                                                'inline-flex size-10 items-center justify-center rounded-full text-body text-text-primary hover:bg-surface-sunken disabled:cursor-not-allowed disabled:text-text-disabled disabled:hover:bg-transparent',
                                                iso === today &&
                                                    'font-semibold text-text-link ring-1 ring-border-focus ring-inset',
                                                iso === value &&
                                                    'bg-surface-primary text-text-on-primary hover:bg-surface-primary-hover',
                                            )}
                                        >
                                            {number(fromIso(iso).day)}
                                        </button>
                                    </td>
                                ),
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
