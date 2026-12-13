// Loads the translation files of one language (plan-WP-06 decision 14): every namespace folder
// lang/json/<namespace>/<locale>.json, merged. Vite splits them per file, so a page never ships the
// other language.
import type { Locale, Messages } from './i18n';

const files = import.meta.glob<{ default: Messages }>(
    '../../../../lang/json/*/*.json',
);

const cache = new Map<Locale, Promise<Messages>>();

export function loadMessages(locale: Locale): Promise<Messages> {
    let loading = cache.get(locale);

    if (!loading) {
        const loaders = Object.entries(files)
            .filter(([path]) => path.endsWith(`/${locale}.json`))
            .map(([, load]) => load().then((module) => module.default));

        loading = Promise.all(loaders).then((parts) =>
            Object.assign({}, ...parts),
        );
        cache.set(locale, loading);
    }

    return loading;
}
