// A file of its own: a page that only shows cards takes it from here and starts without what admin-page.tsx needs for saving (the
// second step, the codes, the toast: 33 kB).
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** A white card with a heading (Figma: the right-hand cards of AD-07, AD-32, AD-38). */
export function AdminCard({
    title,
    description,
    actions,
    headingLevel = 2,
    className,
    children,
}: {
    title?: string;
    description?: ReactNode;
    actions?: ReactNode;
    headingLevel?: 2 | 3;
    className?: string;
    children?: ReactNode;
}) {
    const Heading = headingLevel === 2 ? 'h2' : 'h3';

    return (
        <section
            className={cn(
                'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            {title || actions ? (
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-1">
                        {title ? (
                            <Heading className="text-h2 text-text-primary">
                                {title}
                            </Heading>
                        ) : null}
                        {description ? (
                            <p className="text-small text-text-secondary">
                                {description}
                            </p>
                        ) : null}
                    </div>
                    {actions ? (
                        <div className="flex flex-wrap items-center gap-2">
                            {actions}
                        </div>
                    ) : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}
