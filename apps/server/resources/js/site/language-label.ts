// A file of its own: the page of one doctor needs this word and none of the filters, whose fields weigh 32 kB (NFR-03).
import type { Locale, Translate } from '@/kit/i18n/i18n';

/** Our own words for the two languages of the product, as on the doctor card. */
export function languageLabel(
    code: string,
    locale: Locale,
    t: Translate,
): string {
    if (code === 'bn' || code === 'en') {
        return t(`data.doctor.language_${code}`);
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'language' }).of(code) ??
            code
        );
    } catch {
        return code;
    }
}
