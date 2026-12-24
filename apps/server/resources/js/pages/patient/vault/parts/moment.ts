// A day and time in the words of these pages.
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';

/** As the kit writes it, but on a narrow phone "am" and "pm" stay on the line of their time. */
export function useMoment(): (moment: string | Date) => string {
    const { digits } = useI18n();

    return (moment) =>
        formatDateTime(moment, { digits }).replace(/ (?=[ap]m$)/, '\u00a0');
}
