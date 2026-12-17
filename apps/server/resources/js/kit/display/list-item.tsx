// ListItem 48:352: Navigation (link, chevron), Value (a value and chevron), Two-line (subtitle),
// Toggle (pass the switch as `trailing`). Pressed = the active colour. One 44 px+ row in a <ul>.
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export function ListItem({
    title,
    subtitle,
    icon,
    value,
    href,
    onClick,
    trailing,
    className,
}: {
    title: ReactNode;
    subtitle?: ReactNode;
    icon?: LucideIcon;
    value?: ReactNode;
    /** Navigation: an Inertia link. */
    href?: string;
    /** An action on this page: a button. */
    onClick?: () => void;
    /** A control at the end (a switch for the Toggle kind); the row is then not clickable. */
    trailing?: ReactNode;
    className?: string;
}) {
    const interactive = href !== undefined || onClick !== undefined;
    const row = cn(
        'flex min-h-touch w-full items-center gap-3 rounded-md px-3 py-2 text-left',
        interactive &&
            'transition-colors hover:bg-surface-sunken active:bg-surface-sunken motion-reduce:transition-none',
    );
    const content = (
        <>
            {icon ? <Icon icon={icon} tone="primary" /> : null}
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="text-body-strong text-text-primary">
                    {title}
                </span>
                {subtitle ? (
                    <span className="text-caption-regular text-text-secondary">
                        {subtitle}
                    </span>
                ) : null}
            </span>
            {value ? (
                <span className="text-body text-text-secondary">{value}</span>
            ) : null}
            {trailing}
            {interactive ? (
                <Icon icon={ChevronRight} size="sm" tone="default" />
            ) : null}
        </>
    );

    return (
        <li className={className}>
            {href !== undefined ? (
                <Link href={href} className={row}>
                    {content}
                </Link>
            ) : onClick !== undefined ? (
                <button type="button" onClick={onClick} className={row}>
                    {content}
                </button>
            ) : (
                <div className={row}>{content}</div>
            )}
        </li>
    );
}
