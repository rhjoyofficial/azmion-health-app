// Loads the translation files of one language (plan-WP-06 decision 14): every namespace folder
// lang/json/<namespace>/<locale>.json, merged. Vite splits them per file, so a page never ships the
// other language.
import type { Locale, Messages } from './i18n';

type FileLoader = () => Promise<{ default: Messages }>;

/**
 * A loader over a set of translation files. A successful load is kept (one fetch per language).
 * A failed load is retried once, and a failure is never kept, so the next call tries again
 * (verifier round 2, LOW 5).
 */
export function createMessageLoader(
    files: Record<string, FileLoader>,
): (locale: Locale) => Promise<Messages> {
    const cache = new Map<Locale, Promise<Messages>>();

    const fetchAll = (locale: Locale): Promise<Messages> =>
        Promise.all(
            Object.entries(files)
                .filter(([path]) => path.endsWith(`/${locale}.json`))
                .map(([, load]) => load().then((module) => module.default)),
        ).then((parts) => Object.assign({}, ...parts) as Messages);

    return (locale) => {
        const kept = cache.get(locale);

        if (kept) {
            return kept;
        }

        const attempt = fetchAll(locale).catch(() => fetchAll(locale));
        cache.set(locale, attempt);
        attempt.catch(() => {
            if (cache.get(locale) === attempt) {
                cache.delete(locale);
            }
        });

        return attempt;
    };
}

export const loadMessages = createMessageLoader(
    import.meta.glob<{ default: Messages }>('../../../../lang/json/*/*.json'),
);
