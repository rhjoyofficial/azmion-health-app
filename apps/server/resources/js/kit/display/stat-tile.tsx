// Stat tile 48:556: label, value, and a trend (Up green, Down red, Flat grey) with an icon and
// words for screen readers. The value goes through the formatters when it is a number.
import { ChevronDown, ChevronUp, Minus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

const trends = {
    up: { icon: ChevronUp, tone: 'text-text-success', key: 'data.stat.up' },
    down: {
        icon: ChevronDown,
        tone: 'text-text-danger',
        key: 'data.stat.down',
    },
    flat: { icon: Minus, tone: 'text-text-secondary', key: 'data.stat.flat' },
} as const;

export function StatTile({
    label,
    value,
    delta,
    trend = 'flat',
    className,
}: {
    label: ReactNode;
    /** A whole number (formatted) or ready content such as <MoneyText />. */
    value: number | ReactNode;
    delta?: ReactNode;
    /** null: nothing is compared, so nothing is said about it. */
    trend?: keyof typeof trends | null;
    className?: string;
}) {
    const { t, digits, grouping } = useI18n();
    const look = trend === null ? null : trends[trend];

    return (
        <div
            className={cn(
                'flex flex-col gap-1 rounded-md border border-border-default bg-surface-card p-4 shadow-card',
                className,
            )}
        >
            <span className="text-caption-regular text-text-secondary">
                {label}
            </span>
            <span className="text-h1 text-text-primary tabular-nums">
                {typeof value === 'number'
                    ? formatNumber(value, { digits, grouping })
                    : value}
            </span>
            {look === null ? null : (
                <span
                    className={cn(
                        'flex items-center gap-1 text-caption',
                        look.tone,
                    )}
                >
                    <Icon icon={look.icon} size="sm" />
                    <span className={delta ? 'sr-only' : undefined}>
                        {t(look.key)}
                    </span>
                    {delta}
                </span>
            )}
        </div>
    );
}
