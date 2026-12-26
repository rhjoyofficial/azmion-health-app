// The days and the free times of one doctor (PA-26, WB-19), used where a time is chosen and where a
// booking is moved. It shows what the server sent and works out nothing: which day is free, which time
// can still be sold and what it costs all come with the props. A press on a day asks the page for that
// day (`onDay`), a press on a time only says which one (`onPick`).
import { Check } from 'lucide-react';
import { useEffect, useId, useRef } from 'react';
import type { ReactNode } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { FreeDay, FreeTime } from '@/types/booking-pages';

/** Noon of that day in Dhaka: the same calendar day in every way of formatting it. */
const noonOf = (day: string) => `${day}T12:00:00+06:00`;

const weekdayOf = (day: string) => new Date(`${day}T00:00:00Z`).getUTCDay();

function PickButton({
    chosen,
    className,
    children,
    ...props
}: {
    chosen: boolean;
    disabled?: boolean;
    onClick: () => void;
    className?: string;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-pressed={chosen}
            className={cn(
                'min-h-touch rounded-md border px-3 text-label transition-colors disabled:cursor-not-allowed disabled:border-border-default disabled:bg-surface-sunken disabled:text-text-disabled motion-reduce:transition-none',
                chosen
                    ? 'border-surface-primary bg-surface-primary-subtle text-text-link'
                    : 'border-border-strong bg-surface-card text-text-primary hover:bg-surface-sunken',
                className,
            )}
            {...props}
        >
            {children}
        </button>
    );
}

export function SlotPicker<T extends FreeTime>({
    day,
    days,
    times,
    value,
    onDay,
    onPick,
    priceOf,
    disabled = false,
    error,
    className,
}: {
    /** The day whose times are shown. */
    day: string;
    days: FreeDay[];
    times: T[];
    /** The id of the time that is chosen; null = none. */
    value: string | null;
    onDay: (day: string) => void;
    onPick: (slotId: string) => void;
    /** What stands under a time ("500৳"); left out = no price line. */
    priceOf?: (time: T) => string | null;
    disabled?: boolean;
    /** What the server said about the time that was sent. */
    error?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const dayId = useId();
    const timeId = useId();
    const errorId = useId();
    const strip = useRef<HTMLDivElement>(null);
    const refusal = useRef<HTMLDivElement>(null);
    const askedForDay = useRef(false);
    const anyFree = days.some((one) => one.free > 0);

    // The chosen day may stand far to the right of a small screen.
    useEffect(() => {
        const row = strip.current;
        const chosen = row?.querySelector<HTMLElement>('[aria-pressed="true"]');

        if (row && chosen) {
            row.scrollLeft =
                chosen.offsetLeft - (row.clientWidth - chosen.clientWidth) / 2;
        }
    }, [day]);

    // A browser takes the focus off a button that is shut while the page asks the server. When the answer is there and the focus
    // stands nowhere, it goes to what the answer is about: the day that was asked for, or the refusal.
    useEffect(() => {
        if (disabled) {
            return;
        }

        const wasDay = askedForDay.current;
        askedForDay.current = false;

        if (document.activeElement !== document.body) {
            return;
        }
        if (wasDay) {
            strip.current
                ?.querySelector<HTMLElement>('[aria-pressed="true"]')
                ?.focus();
        } else if (error) {
            refusal.current?.focus();
        }
    }, [disabled, error]);

    return (
        <div className={cn('flex min-w-0 flex-col gap-4', className)}>
            <div className="flex min-w-0 flex-col gap-2">
                <h3 id={dayId} className="text-label text-text-primary">
                    {t('booking_find.times.day')}
                </h3>
                <div
                    ref={strip}
                    role="group"
                    aria-labelledby={dayId}
                    className="relative flex gap-2 overflow-x-auto p-1"
                >
                    {days.map((one) => {
                        const free =
                            one.free > 0
                                ? t('booking_find.times.free', {
                                      n: format.number(one.free),
                                  })
                                : t('booking_find.times.full');

                        return (
                            <PickButton
                                key={one.day}
                                chosen={one.day === day}
                                disabled={disabled || one.free === 0}
                                onClick={() => {
                                    askedForDay.current = true;
                                    onDay(one.day);
                                }}
                                className="flex shrink-0 flex-col items-center justify-center gap-0.5 py-2 whitespace-nowrap"
                            >
                                <span className="flex items-center gap-1">
                                    {one.day === day ? (
                                        <Icon icon={Check} size="sm" />
                                    ) : null}
                                    {t(
                                        `forms.calendar.weekday.${weekdayOf(one.day)}`,
                                    )}
                                </span>{' '}
                                {/* Day and month; nobody books a year ahead. */}
                                <span>
                                    {format.date(noonOf(one.day)).slice(0, 5)}
                                </span>{' '}
                                <span className="text-caption">{free}</span>
                            </PickButton>
                        );
                    })}
                </div>
            </div>
            <div className="flex min-w-0 flex-col gap-2">
                <h3 id={timeId} className="text-label text-text-primary">
                    {t('booking_find.times.time')}
                </h3>
                {error ? (
                    <div
                        ref={refusal}
                        id={errorId}
                        role="alert"
                        tabIndex={-1}
                        className="scroll-mt-24 outline-none"
                    >
                        <Alert tone="danger" title={error} />
                    </div>
                ) : null}
                {times.length === 0 ? (
                    <p role="status" className="text-body text-text-primary">
                        {t(
                            anyFree
                                ? 'booking_find.times.none_title'
                                : 'booking_find.times.none_any_title',
                        )}{' '}
                        {t(
                            anyFree
                                ? 'booking_find.times.none_body'
                                : 'booking_find.times.none_any_body',
                        )}
                    </p>
                ) : (
                    <div
                        role="group"
                        aria-labelledby={timeId}
                        aria-describedby={error ? errorId : undefined}
                        className="grid grid-cols-[repeat(auto-fill,minmax(7rem,1fr))] gap-2"
                    >
                        {times.map((time) => {
                            const price = priceOf?.(time) ?? null;

                            return (
                                <PickButton
                                    key={time.id}
                                    chosen={time.id === value}
                                    disabled={disabled}
                                    onClick={() => onPick(time.id)}
                                    className="flex flex-col items-center justify-center py-2"
                                >
                                    <span className="flex items-center gap-1 whitespace-nowrap">
                                        {time.id === value ? (
                                            <Icon icon={Check} size="sm" />
                                        ) : null}
                                        {format.time(time.startsAt)}
                                    </span>
                                    {price === null ? null : (
                                        <>
                                            <span className="sr-only">,</span>{' '}
                                            <span className="text-caption">
                                                {price}
                                            </span>
                                        </>
                                    )}
                                </PickButton>
                            );
                        })}
                    </div>
                )}
            </div>
        </div>
    );
}
