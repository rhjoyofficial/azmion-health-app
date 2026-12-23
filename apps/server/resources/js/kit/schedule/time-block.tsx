// TimeBlock: one stretch of time in a WeekGrid, such as working hours or a shift: the times, and one or two grey lines
// under them. With `onOpen` the whole block is a button.
import { Pencil } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

const box =
    'flex w-full min-w-0 flex-col gap-1 rounded-md bg-surface-primary-subtle px-3 py-2 text-left';

export function TimeBlock({
    times,
    details,
    onOpen,
    openLabel,
    className,
}: {
    /** "9:00 am to 1:00 pm" */
    times: string;
    details?: ReactNode;
    onOpen?: () => void;
    /** What the button does, for a screen reader: "Change". */
    openLabel?: string;
    className?: string;
}) {
    const body = (
        <>
            <span className="flex w-full items-start justify-between gap-2 text-body-strong text-text-primary">
                <span className="min-w-0">
                    {onOpen && openLabel ? (
                        <span className="sr-only">{openLabel}:</span>
                    ) : null}{' '}
                    {times}
                </span>
                {onOpen ? (
                    <Icon icon={Pencil} size="sm" className="mt-1" />
                ) : null}
            </span>{' '}
            {details ? (
                <span className="flex flex-col text-caption-regular text-text-secondary">
                    {details}
                </span>
            ) : null}
        </>
    );

    return onOpen ? (
        <button
            type="button"
            onClick={onOpen}
            className={cn(
                box,
                'min-h-touch transition-colors hover:bg-surface-primary-subtle-hover active:bg-surface-primary-subtle-pressed motion-reduce:transition-none',
                className,
            )}
        >
            {body}
        </button>
    ) : (
        <div className={cn(box, className)}>{body}</div>
    );
}
