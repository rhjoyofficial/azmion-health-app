// The measure and the bands of a website page (Figma WB-01 to WB-09): 1200 px of content between the
// same edges as the footer, on a ground that changes from band to band.
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** The edges of the page, the same as the footer's. */
export const PAGE_EDGES =
    'mx-auto w-full max-w-[90rem] px-30 max-xl:px-6 max-md:px-4';

export type BandTone = 'page' | 'card';

const tones: Record<BandTone, string> = {
    page: 'bg-surface-page',
    card: 'bg-surface-card',
};

export function Band({
    tone = 'page',
    className,
    children,
}: {
    tone?: BandTone;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={tones[tone]}>
            <div className={cn(PAGE_EDGES, 'py-20 max-md:py-10', className)}>
                {children}
            </div>
        </div>
    );
}

/** A band with its heading; `more` is the link to the whole of it. */
export function Section({
    title,
    tone,
    more,
    children,
}: {
    title: string;
    tone?: BandTone;
    more?: ReactNode;
    children: ReactNode;
}) {
    return (
        <Band tone={tone}>
            <section className="flex flex-col gap-10 max-md:gap-5">
                <h2 className="text-h1 break-words text-text-primary">
                    {title}
                </h2>
                {children}
                {more}
            </section>
        </Band>
    );
}

/** The top of a page: its one h1 and the lead sentence. */
export function PageHeader({
    title,
    summary,
    children,
}: {
    title: string;
    summary?: string | null;
    children?: ReactNode;
}) {
    return (
        <header className="flex max-w-3xl flex-col items-start gap-3">
            <h1 className="max-w-full text-title break-words text-text-primary max-md:text-display">
                {title}
            </h1>
            {summary ? (
                <p className="max-w-full text-body-l break-words text-text-secondary">
                    {summary}
                </p>
            ) : null}
            {children}
        </header>
    );
}
