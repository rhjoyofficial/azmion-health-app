// WeekGrid: seven days side by side on a wide screen, one below the other on a phone. It knows no plan and no roster:
// the caller gives each day its name and what stands in it (TimeBlock), so DC-17, AD-12 and AD-14 share it.
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type WeekGridDay = {
    key: string;
    /** "Sunday" */
    name: string;
    /** A second line under the name, such as the date. */
    note?: string;
    /** The blocks of the day; an empty list shows `empty`. */
    blocks: { key: string; content: ReactNode }[];
    /** The button that adds something to this day. */
    action?: ReactNode;
};

export function WeekGrid({
    label,
    days,
    empty,
    headingLevel = 3,
    className,
}: {
    /** The name of the whole list for a screen reader. */
    label: string;
    days: WeekGridDay[];
    /** The words of a day with nothing in it. */
    empty: string;
    headingLevel?: 3 | 4;
    className?: string;
}) {
    const Heading = headingLevel === 3 ? 'h3' : 'h4';

    return (
        <ul
            aria-label={label}
            className={cn(
                'grid gap-3 sm:grid-cols-2 xl:grid-cols-7',
                className,
            )}
        >
            {days.map((day) => (
                <li
                    key={day.key}
                    className="flex min-w-0 flex-col gap-2 rounded-md border border-border-default p-3 xl:p-2"
                >
                    <Heading className="text-label text-text-primary">
                        {day.name}
                        {day.note ? (
                            <span className="block text-caption-regular text-text-secondary">
                                {day.note}
                            </span>
                        ) : null}
                    </Heading>
                    {day.blocks.length === 0 ? (
                        <p className="text-caption-regular text-text-secondary">
                            {empty}
                        </p>
                    ) : (
                        day.blocks.map((block) => (
                            <div key={block.key} className="min-w-0">
                                {block.content}
                            </div>
                        ))
                    )}
                    {day.action ? (
                        <div className="mt-auto">{day.action}</div>
                    ) : null}
                </li>
            ))}
        </ul>
    );
}
