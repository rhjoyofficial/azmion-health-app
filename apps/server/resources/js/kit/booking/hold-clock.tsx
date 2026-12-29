// The time that is held for this booking runs out (plan-WP-12 decision 16): ten minutes from the pick, no extension. It counts by
// the clock of the server: the phone only says how much time went by since the server spoke. A screen reader hears it at 5, 2
// and 1 minute and at the end, not every second.
import { Timer } from 'lucide-react';
import { useEffect, useEffectEvent, useState } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { formatClock } from './clock';

const SPOKEN_MINUTES = [1, 2, 5];

type Start = { serverNow: string; date: number; ticks: number };

/** When this window heard each time of the server first. "Back" draws a page with its old props, and its clock goes on, not anew. */
const heard = new Map<string, Start>();

const clocks = () => ({ date: Date.now(), ticks: performance.now() });

function startAt(serverNow: string): Start {
    const start = heard.get(serverNow) ?? { serverNow, ...clocks() };

    heard.set(serverNow, start);

    return start;
}

/** For tests, where one time stands for many pages. */
export function forgetTimes(): void {
    heard.clear();
}

/** Whole seconds until `payBy`, never below 0. */
export function useHeldSeconds(payBy: string, serverNow: string): number {
    const [start, setStart] = useState(() => startAt(serverNow));
    const [now, setNow] = useState(clocks);

    // Every answer of the server sets the clock again.
    if (start.serverNow !== serverNow) {
        const next = startAt(serverNow);

        setStart(next);
        setNow(clocks());
    }

    // Two clocks: one stands still while the phone sleeps, the other jumps when somebody sets it. The later one counts.
    const passed = Math.max(0, now.date - start.date, now.ticks - start.ticks);
    const left = Math.ceil(
        (Date.parse(payBy) - Date.parse(serverNow) - passed) / 1000,
    );
    const isOver = left <= 0;

    useEffect(() => {
        if (isOver) {
            return;
        }

        const look = () => setNow(clocks());
        const timer = window.setInterval(look, 500);

        // A phone that comes out of the pocket must not show the old time.
        document.addEventListener('visibilitychange', look);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', look);
        };
    }, [isOver]);

    return Math.max(0, left);
}

export type ClockWords = {
    left: string;
    short: string;
    over: string;
    spoken: (minutes: number) => string;
};

export function HoldClock({
    payBy,
    serverNow,
    words,
    onOver,
}: {
    payBy: string;
    serverNow: string;
    /** What the clock says when it is not the time to pay that runs out. */
    words?: ClockWords;
    /** Once, when the time is over. */
    onOver?: () => void;
}) {
    const { t, digits } = useI18n();
    const left = useHeldSeconds(payBy, serverNow);
    const isOver = left === 0;
    const over = useEffectEvent(() => onOver?.());

    useEffect(() => {
        if (isOver) {
            over();
        }
    }, [isOver]);

    const spoken = SPOKEN_MINUTES.find((minutes) => left <= minutes * 60);
    const isShort = left <= 120;
    const say: ClockWords = words ?? {
        left: t('booking_steps.clock.left'),
        short: t('booking_steps.clock.short'),
        over: t('booking_steps.clock.over'),
        spoken: (minutes) => t('booking_steps.clock.spoken', { minutes }),
    };

    return (
        <div
            className={cn(
                'flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md px-4 py-3',
                isShort
                    ? 'bg-surface-warning-subtle'
                    : 'bg-surface-info-subtle',
            )}
        >
            <Icon
                icon={Timer}
                className={isShort ? 'text-text-warning' : 'text-text-info'}
            />
            {isOver ? (
                <p className="text-body-strong text-text-warning">{say.over}</p>
            ) : (
                <p
                    className={cn(
                        'min-w-0 flex-1 text-body',
                        isShort ? 'text-text-warning' : 'text-text-info',
                    )}
                >
                    {isShort ? say.short : say.left}{' '}
                    <strong
                        role="timer"
                        className="text-body-strong whitespace-nowrap tabular-nums"
                    >
                        {formatClock(left, digits)}
                    </strong>
                </p>
            )}
            <span role="status" className="sr-only">
                {isOver
                    ? say.over
                    : spoken === undefined
                      ? null
                      : say.spoken(spoken)}
            </span>
        </div>
    );
}
