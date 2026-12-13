// FilterChip 45:328: Default, Selected (check mark, aria-pressed), Focus, Disabled; optional count.
import { Check } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function FilterChip({
    selected,
    onSelectedChange,
    count,
    children,
    className,
    type = 'button',
    ...props
}: Omit<ComponentProps<'button'>, 'onChange'> & {
    selected: boolean;
    onSelectedChange: (selected: boolean) => void;
    count?: number;
    children: ReactNode;
}) {
    const { digits, grouping } = useI18n();

    return (
        <button
            type={type}
            aria-pressed={selected}
            onClick={() => onSelectedChange(!selected)}
            className={cn(
                'inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3.5 text-label transition-colors disabled:cursor-not-allowed disabled:border-border-default disabled:bg-surface-sunken disabled:text-text-disabled motion-reduce:transition-none',
                selected
                    ? 'border-surface-primary bg-surface-primary-subtle text-primary-700'
                    : 'border-border-strong bg-surface-card text-text-primary hover:bg-surface-sunken',
                className,
            )}
            {...props}
        >
            {selected ? <Icon icon={Check} size="sm" /> : null}
            {children}
            {count === undefined ? null : (
                <span className="rounded-full bg-surface-sunken px-1.5 text-caption text-text-secondary">
                    {formatNumber(count, { digits, grouping })}
                </span>
            )}
        </button>
    );
}
