// Translation runtime (plan-WP-06 decisions 14, 15, 19, R18): t(key, values) with {placeholder}
// replacement and English plurals (key.one / key.other by `count`; Bangla always .other).
// Number values follow the digit setting and only `count` is grouped (numberText); digits written
// in the text itself ("999") are never touched. A missing key shows the key and logs an error in development.
import { createContext, useContext, useMemo } from 'react';
import type { ReactNode } from 'react';
import type { Digits, Grouping } from './format';
import { applyDigits, formatNumber } from './format';

export type Locale = 'bn' | 'en';
export type Messages = Record<string, string>;
export type TranslationValues = Record<string, string | number>;
export type Translate = (key: string, values?: TranslationValues) => string;

/**
 * A number value in a message (R18, verifier round 1 LOW 6). Only `count` is a quantity: it is
 * grouped (1,25,000). Any other number (a year, a version) keeps its digits as written. Both follow
 * the digit setting, and a number that cannot be grouped (a fraction, NaN, beyond 2^53) is written
 * as it is instead of throwing. Money and other quantities: format them first (useFormat) and
 * pass the text.
 */
function numberText(
    name: string,
    value: number,
    digits: Digits,
    grouping: Grouping,
): string {
    if (name === 'count' && Number.isSafeInteger(value)) {
        return formatNumber(value, { digits, grouping });
    }

    return applyDigits(String(value), digits);
}

export function createTranslator(
    locale: Locale,
    messages: Messages,
    digits: Digits,
    grouping: Grouping,
): Translate {
    return (key, values = {}) => {
        let template = messages[key];

        if (template === undefined && typeof values.count === 'number') {
            const form =
                locale === 'en' && values.count === 1 ? 'one' : 'other';
            template = messages[`${key}.${form}`] ?? messages[`${key}.other`];
        }

        if (template === undefined) {
            if (import.meta.env.DEV) {
                console.error(`Missing translation: ${key} (${locale})`);
            }

            return key;
        }

        return template.replace(/\{(\w+)\}/g, (whole, name: string) => {
            const value = values[name];

            if (value === undefined) {
                return whole;
            }

            return typeof value === 'number'
                ? numberText(name, value, digits, grouping)
                : value;
        });
    };
}

interface I18nValue {
    locale: Locale;
    digits: Digits;
    grouping: Grouping;
    t: Translate;
}

const I18nContext = createContext<I18nValue | null>(null);

export function I18nProvider({
    locale,
    messages,
    digits,
    grouping,
    children,
}: {
    locale: Locale;
    messages: Messages;
    digits: Digits;
    grouping: Grouping;
    children: ReactNode;
}) {
    const value = useMemo(
        () => ({
            locale,
            digits,
            grouping,
            t: createTranslator(locale, messages, digits, grouping),
        }),
        [locale, messages, digits, grouping],
    );

    return <I18nContext value={value}>{children}</I18nContext>;
}

/** t(), the locale and the digit settings; outside a provider, English keys come back as-is. */
export function useI18n(): I18nValue {
    const value = useContext(I18nContext);

    if (value === null) {
        throw new Error('useI18n() needs an <I18nProvider> above it.');
    }

    return value;
}
