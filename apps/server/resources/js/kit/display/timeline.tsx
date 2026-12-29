// Timeline item 48:398: Done (filled dot), Current (ring, aria-current="step"), Upcoming (grey).
// The state is also written in words for screen readers; colour is never the only signal.
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

/** `event` = something that happened, no step of a process: it has no state to say. */
export type TimelineState = 'done' | 'current' | 'upcoming' | 'event';

export function Timeline({
    label,
    children,
    className,
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <ol aria-label={label} className={cn('flex flex-col', className)}>
            {children}
        </ol>
    );
}

const dots: Record<TimelineState, string> = {
    done: 'bg-surface-primary',
    current: 'border-2 border-surface-primary bg-surface-card',
    upcoming: 'bg-border-strong',
    event: 'bg-surface-primary',
};

export function TimelineItem({
    state,
    title,
    meta,
    children,
    last = false,
    className,
}: {
    state: TimelineState;
    title: ReactNode;
    meta?: ReactNode;
    children?: ReactNode;
    last?: boolean;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <li
            aria-current={state === 'current' ? 'step' : undefined}
            className={cn('relative flex gap-3 pb-4', className)}
        >
            <span
                aria-hidden
                className="relative flex w-3 shrink-0 justify-center"
            >
                <span
                    className={cn('mt-1.5 size-2.5 rounded-full', dots[state])}
                />
                {last ? null : (
                    <span className="absolute top-5 bottom-0 w-px bg-border-default" />
                )}
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                {state === 'event' ? null : (
                    <span className="sr-only">
                        {t(`data.timeline.${state}`)}
                    </span>
                )}
                <span
                    className={cn(
                        'text-body-strong',
                        state === 'upcoming'
                            ? 'text-text-secondary'
                            : 'text-text-primary',
                    )}
                >
                    {title}
                </span>
                {meta ? (
                    <span className="text-caption-regular text-text-secondary">
                        {meta}
                    </span>
                ) : null}
                {children}
            </div>
        </li>
    );
}
