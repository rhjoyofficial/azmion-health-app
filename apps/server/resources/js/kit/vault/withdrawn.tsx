// Reports that a lab took back after a doctor had read them (plan-WP-22 decision 17): the line stays, the pictures are gone.
import { FileX2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';

export function WithdrawnPapers({
    title,
    why,
    lines,
    children,
}: {
    title: string;
    why: string;
    /** One finished sentence for each report. */
    lines: string[];
    /** What to do now. */
    children?: ReactNode;
}) {
    if (lines.length === 0) {
        return null;
    }

    return (
        <section
            aria-label={title}
            className="flex items-start gap-3 rounded-lg bg-surface-warning-subtle p-4 text-text-warning"
        >
            <Icon icon={FileX2} />
            <div className="flex min-w-0 flex-1 flex-col gap-2">
                <h2 className="text-body-strong">{title}</h2>
                <p className="text-body">{why}</p>
                <ul className="list-disc pl-5 text-body">
                    {lines.map((line, index) => (
                        <li key={index} className="wrap-anywhere">
                            {line}
                        </li>
                    ))}
                </ul>
                {children}
            </div>
        </section>
    );
}
