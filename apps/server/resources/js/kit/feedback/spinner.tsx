// Spinner and Progress 45:367: ring (indeterminate), bar (determinate or indeterminate).
import { cn } from '@/lib/utils';
import { useI18n } from '@/kit/i18n/i18n';

/** A ring that turns; announces "Loading" unless `label` says otherwise (or `decorative`). */
export function Spinner({
    label,
    decorative = false,
    size = 'md',
    className,
}: {
    label?: string;
    decorative?: boolean;
    size?: 'sm' | 'md' | 'lg';
    className?: string;
}) {
    const { t } = useI18n();
    const sizes = { sm: 'size-4', md: 'size-6', lg: 'size-10' };

    return (
        <span
            role={decorative ? undefined : 'status'}
            aria-hidden={decorative ? true : undefined}
            className={cn('inline-flex', className)}
        >
            <span
                className={cn(
                    'animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none',
                    sizes[size],
                )}
            />
            {decorative ? null : (
                <span className="sr-only">{label ?? t('common.loading')}</span>
            )}
        </span>
    );
}

/** A bar: `value` 0 to 100 for known progress, no value for "busy, unknown how long". */
export function Progress({
    value,
    label,
    className,
}: {
    value?: number;
    label?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const known = value !== undefined;
    const clamped = known ? Math.min(100, Math.max(0, Math.round(value))) : 0;

    return (
        <div
            role="progressbar"
            aria-label={label ?? t('common.progress.label')}
            aria-valuemin={known ? 0 : undefined}
            aria-valuemax={known ? 100 : undefined}
            aria-valuenow={known ? clamped : undefined}
            className={cn(
                'h-1.5 w-full overflow-hidden rounded-full bg-surface-sunken',
                className,
            )}
        >
            <div
                className={cn(
                    'h-full rounded-full bg-surface-primary transition-[width] motion-reduce:transition-none',
                    !known && 'w-1/3 animate-pulse',
                )}
                style={known ? { width: `${clamped}%` } : undefined}
            />
        </div>
    );
}
