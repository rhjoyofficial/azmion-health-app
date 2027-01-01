// How a cell of a report is written: each by the unit of its column, in the digits of the reader.
import { applyDigits, formatNumber, formatResult } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { ReportUnit } from '@/types/report-pages';

/** 2027-01-15 -> 15/01/2027, 2027-01 -> 01/2027 */
const turned = (iso: string) => iso.split('-').reverse().join('/');

export function useCells() {
    const { t, digits, grouping } = useI18n();
    const options = { digits, grouping };

    return {
        date: (iso: string) => applyDigits(turned(iso), digits),
        /** null: there is none. undefined: it is hidden. */
        cell: (value: string | number | null | undefined, unit: ReportUnit) => {
            if (value === undefined) {
                return t('reports.hidden');
            }

            if (value === null) {
                return '';
            }

            if (typeof value === 'string') {
                return unit === 'day' || unit === 'month'
                    ? applyDigits(turned(value), digits)
                    : value;
            }

            if (unit === 'taka') {
                return formatResult(value, options);
            }

            return unit === 'seconds'
                ? t('reports.minutes', {
                      minutes: formatNumber(Math.floor(value / 60), options),
                      seconds: formatNumber(value % 60, options),
                  })
                : formatNumber(value, options);
        },
    };
}
