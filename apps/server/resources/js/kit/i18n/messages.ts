// Loads the translation files of one language (plan-WP-06 decision 14): every namespace folder
// lang/json/<namespace>/<locale>.json, merged. Vite splits them per file, so a page never ships the
// other language.
import type { Locale, Messages } from './i18n';

type FileLoader = () => Promise<{ default: Messages }>;

type FetchJson = (url: string) => Promise<Messages>;

const fetchJson: FetchJson = (url) =>
    fetch(url, { cache: 'no-store' }).then((response) => {
        if (!response.ok) {
            throw new Error(`HTTP ${response.status} for ${url}`);
        }

        return response.json() as Promise<Messages>;
    });

/**
 * A loader over a set of translation files. A successful load is kept (one fetch per language).
 * A failed load is retried once, and a failure is never kept, so the next call tries again
 * (verifier round 2, LOW 5). The retry fetches each file's built URL with a fresh `?retry=`
 * query (verifier round 3, LOW 6): a browser may keep a failed module import in its module map,
 * so importing the same chunk again could fail without asking the network.
 */
export function createMessageLoader(
    files: Record<string, FileLoader>,
    urls: Record<string, string> = {},
    fetchFile: FetchJson = fetchJson,
): (locale: Locale) => Promise<Messages> {
    const cache = new Map<Locale, Promise<Messages>>();
    const ofLocale = (locale: Locale) =>
        Object.entries(files).filter(([path]) =>
            path.endsWith(`/${locale}.json`),
        );
    const merge = (parts: Messages[]) =>
        Object.assign({}, ...parts) as Messages;

    const firstTry = (locale: Locale): Promise<Messages> =>
        Promise.all(
            ofLocale(locale).map(([, load]) =>
                load().then((module) => module.default),
            ),
        ).then(merge);

    const retry = (locale: Locale): Promise<Messages> => {
        const fresh = Date.now().toString(36);

        return Promise.all(
            ofLocale(locale).map(([path, load]) => {
                const url = urls[path];

                return url
                    ? fetchFile(`${url}?retry=${fresh}`)
                    : load().then((module) => module.default);
            }),
        ).then(merge);
    };

    return (locale) => {
        const kept = cache.get(locale);

        if (kept) {
            return kept;
        }

        const attempt = firstTry(locale).catch(() => retry(locale));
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
    // Not `accounts_deletion`: words the server sends to staff as text (CR-28); no page looks them up.
    import.meta.glob<{ default: Messages }>([
        '../../../../lang/json/*/*.json',
        '!../../../../lang/json/accounts_deletion/*.json',
    ]),
    // The built file URLs, for the retry only (a few short strings, no file is fetched up front).
    import.meta.glob<string>(
        [
            '../../../../lang/json/*/*.json',
            '!../../../../lang/json/accounts_deletion/*.json',
        ],
        {
            query: '?url',
            import: 'default',
            eager: true,
        },
    ),
);
