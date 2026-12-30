// The time that is held for this booking runs out (plan-WP-12 decision 16): ten minutes from the pick, no extension. It counts by
// the clock of the server: the phone only says how much time went by since the server spoke. A screen reader hears it at 5, 2
// and 1 minute and at the end, not every second.
import { Timer } from 'lucide-react';
import { useEffect, useEffectEvent } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { formatClock } from './clock';
import { useHeldSeconds } from './held-seconds';

const SPOKEN_MINUTES = [1, 2, 5];

export function HoldClock({
    payBy,
    serverNow,
    onOver,
}: {
    payBy: string;
    serverNow: string;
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
                <p className="text-body-strong text-text-warning">
                    {t('booking_steps.clock.over')}
                </p>
            ) : (
                <p
                    className={cn(
                        'min-w-0 flex-1 text-body',
                        isShort ? 'text-text-warning' : 'text-text-info',
                    )}
                >
                    {t(
                        isShort
                            ? 'booking_steps.clock.short'
                            : 'booking_steps.clock.left',
                    )}{' '}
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
                    ? t('booking_steps.clock.over')
                    : spoken === undefined
                      ? null
                      : t('booking_steps.clock.spoken', { minutes: spoken })}
            </span>
        </div>
    );
}
