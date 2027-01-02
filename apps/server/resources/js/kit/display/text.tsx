// MoneyText, NumberText, DateText (design index rules 1 to 7): always through the kit formatters,
// so digits and grouping follow the user's settings. Money is whole taka ("1,250৳"); a fraction
// throws instead of being rounded. Dates are shown in Asia/Dhaka with the moment in `dateTime`.
import {
    formatDate,
    formatDateTime,
    formatMoment,
    formatMoney,
    formatNumber,
    formatTime,
} from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export function MoneyText({
    taka,
    className,
}: {
    /** Whole taka: an integer, or a digit string / bigint beyond 2^53. */
    taka: number | bigint | string;
    className?: string;
}) {
    const { digits, grouping } = useI18n();

    return (
        <span className={cn('tabular-nums', className)}>
            {formatMoney(taka, { digits, grouping })}
        </span>
    );
}

export function NumberText({
    value,
    className,
}: {
    value: number | bigint | string;
    className?: string;
}) {
    const { digits, grouping } = useI18n();

    return (
        <span className={cn('tabular-nums', className)}>
            {formatNumber(value, { digits, grouping })}
        </span>
    );
}

const formatters = {
    date: formatDate,
    time: formatTime,
    datetime: formatDateTime,
    moment: formatMoment,
} as const;

export function DateText({
    value,
    mode = 'date',
    className,
}: {
    /** An ISO moment in UTC, as the server sends it. */
    value: string;
    mode?: keyof typeof formatters;
    className?: string;
}) {
    const { digits, grouping } = useI18n();

    return (
        <time dateTime={value} className={className}>
            {formatters[mode](value, { digits, grouping })}
        </time>
    );
}
