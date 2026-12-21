// The words of lang/json for browser journeys: a test finds buttons and fields by the words a
// person reads, in the page language, so a changed word fails the test where it is used.
import type { Locale } from '@/types/ui-kit';

const files = import.meta.glob<Record<string, string>>(
    '../../../../lang/json/*/*.json',
    { eager: true, import: 'default' },
);
const dictionary: Record<Locale, Record<string, string>> = { bn: {}, en: {} };

for (const [path, words] of Object.entries(files)) {
    const locale = path.endsWith('/bn.json') ? 'bn' : 'en';
    Object.assign(dictionary[locale], words);
}

/** A word of lang/json in the page language, with its {placeholders} filled (a missing key fails). */
export function w(
    locale: Locale,
    key: string,
    values: Record<string, string | number> = {},
): string {
    const text = dictionary[locale][key];

    if (text === undefined) {
        throw new Error(`No ${locale} word ${key}`);
    }

    return text.replace(/\{(\w+)\}/g, (_all, name: string) =>
        String(values[name] ?? `{${name}}`),
    );
}

/** A word as a pattern that matches it literally inside a longer name (labels with a star, a unit). */
export function like(
    locale: Locale,
    key: string,
    values: Record<string, string | number> = {},
): RegExp {
    return new RegExp(
        w(locale, key, values).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'),
    );
}
