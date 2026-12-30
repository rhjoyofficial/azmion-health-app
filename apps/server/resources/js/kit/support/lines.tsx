// The lines of a conversation, oldest on top, for the person and for our people. Who wrote a line stands in words, never only by its side.
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { DateText } from '@/kit/display/text';
import { cn } from '@/lib/utils';
import type { SupportLine } from '@/types/support-pages';

const LINK =
    'inline-flex min-h-touch items-center self-center text-label text-text-link underline underline-offset-4';

export function ChatLines({
    lines,
    label,
    nameOf,
    isOwn,
    older,
    newest,
}: {
    lines: SupportLine[];
    label: string;
    nameOf: (line: SupportLine) => string;
    /** Which side the reader is on. */
    isOwn: (line: SupportLine) => boolean;
    /** The page with what came before, and the way back from there. */
    older: { href: string; label: string } | null;
    newest: { href: string; label: string } | null;
}) {
    return (
        <div className="flex flex-col gap-3">
            <PageLink to={older} />
            <ol aria-label={label} className="flex flex-col gap-3">
                {lines.map((line) => (
                    <li
                        key={line.id}
                        className={cn(
                            'flex max-w-[85%] min-w-0 flex-col gap-1 rounded-lg border p-3',
                            isOwn(line)
                                ? 'self-end border-border-default bg-surface-primary-subtle'
                                : 'self-start border-border-default bg-surface-sunken',
                        )}
                    >
                        <p className="flex flex-wrap items-baseline gap-x-2 text-small text-text-secondary">
                            <span className="text-body-strong break-words text-text-primary">
                                {nameOf(line)}
                            </span>
                            <DateText value={line.at} mode="datetime" />
                        </p>
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {line.body}
                        </p>
                    </li>
                ))}
            </ol>
            <PageLink to={newest} />
        </div>
    );
}

function PageLink({
    to,
}: {
    to: { href: string; label: string } | null;
}): ReactNode {
    return to === null ? null : (
        <Link href={to.href} preserveScroll className={LINK}>
            {to.label}
        </Link>
    );
}
