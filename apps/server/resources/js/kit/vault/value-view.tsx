// One measured value as every page shows it (plan-WP-18 decision 29): the number with its unit, the day, the range the report prints,
// and the marks "dangerous value" and "outside the range" in words and an icon, never colour alone. A dangerous value carries its
// mark with or without an alert, and the words of the danger check stand beside it.
import { ArrowUpDown, FileX2, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    SharedValueRow,
    ValueOrigin,
    ValueRange,
} from '@/types/vault-pages';

export function useRangeWords(): (range: ValueRange) => string {
    const { t, digits } = useI18n();
    const shown = (text: string) => applyDigits(text, digits);

    return ({ low, high }) => {
        if (low !== null && high !== null) {
            return t('vault_values.view.range', {
                low: shown(low),
                high: shown(high),
            });
        }

        return low === null
            ? t('vault_values.view.range_to', { high: shown(high ?? '') })
            : t('vault_values.view.range_from', { low: shown(low) });
    };
}

export function ValueView({
    value,
    children,
}: {
    value: SharedValueRow & {
        source?: ValueOrigin;
        isReportWithdrawn?: boolean;
    };
    /** What can be done with it. */
    children?: ReactNode;
}) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const rangeWords = useRangeWords();

    return (
        <div className="flex min-w-0 flex-col gap-2">
            <p className="text-label text-text-secondary">{value.name}</p>
            <p className="text-h2 wrap-anywhere text-text-primary tabular-nums">
                {applyDigits(value.number, digits)}{' '}
                <span className="text-body text-text-secondary">
                    {value.unit}
                </span>
            </p>
            {value.isDangerous || value.isOutsideRange ? (
                <p className="flex flex-wrap gap-2">
                    {value.isDangerous ? (
                        <Badge tone="danger" icon={TriangleAlert}>
                            {t('vault_values.view.dangerous')}
                        </Badge>
                    ) : null}
                    {value.isOutsideRange ? (
                        <Badge tone="warning" icon={ArrowUpDown}>
                            {t('vault_values.view.outside')}
                        </Badge>
                    ) : null}
                </p>
            ) : null}
            {value.isReportWithdrawn ? (
                <p>
                    <Badge tone="warning" icon={FileX2}>
                        {t('vault_values.view.report_withdrawn')}
                    </Badge>
                </p>
            ) : null}
            {value.warning === null ? null : (
                <p className="text-body-strong text-text-danger">
                    {value.warning}
                </p>
            )}
            <p className="text-caption-regular text-text-secondary">
                {[
                    t('vault_values.view.measured', {
                        date: format.dateTime(value.observedAt),
                    }),
                    ...(value.source === undefined
                        ? []
                        : [t(`vault_values.view.source.${value.source}`)]),
                ].join(' · ')}
            </p>
            {value.range === null ? null : (
                <p className="text-caption-regular text-text-secondary">
                    {rangeWords(value.range)}
                </p>
            )}
            {children}
        </div>
    );
}

/** The numbers of one paper, on the page of the paper; nothing without any. */
export function ValuesOfPaper({
    values,
}: {
    values: (SharedValueRow & { source?: ValueOrigin })[];
}) {
    return (
        <ul className="grid gap-3 sm:grid-cols-2">
            {values.map((value) => (
                <li
                    key={`${value.name} ${value.observedAt} ${value.number}`}
                    className="min-w-0 rounded-md border border-border-default p-3"
                >
                    <ValueView value={value} />
                </li>
            ))}
        </ul>
    );
}
