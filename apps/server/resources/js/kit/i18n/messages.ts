// Loads the translation files of one language (plan-WP-06 decision 14): every namespace folder
// lang/json/<namespace>/<locale>.json, merged. Vite splits them per file, so a page never ships the
// other language, and a page of the public website not the words of the staff (surfaces.ts).
import type { Locale, Messages } from './i18n';
import { surfaceLoads } from './surfaces';
import type { WordSurface } from './surfaces';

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
 * A loader over a set of translation files. A successful load is kept (one fetch per language and
 * surface; a file both surfaces use is one module, so the browser fetches it once).
 * A failed load is retried once, and a failure is never kept, so the next call tries again
 * (verifier round 2, LOW 5). The retry fetches each file's built URL with a fresh `?retry=`
 * query (verifier round 3, LOW 6): a browser may keep a failed module import in its module map,
 * so importing the same chunk again could fail without asking the network.
 */
export function createMessageLoader(
    files: Record<string, FileLoader>,
    urls: Record<string, string> = {},
    fetchFile: FetchJson = fetchJson,
): (locale: Locale, surface?: WordSurface) => Promise<Messages> {
    const cache = new Map<string, Promise<Messages>>();
    const filesOf = (locale: Locale, surface: WordSurface) =>
        Object.entries(files).filter(([path]) => {
            const [folder, file] = path.split('/').slice(-2);

            return file === `${locale}.json` && surfaceLoads(surface, folder!);
        });
    const merge = (parts: Messages[]) =>
        Object.assign({}, ...parts) as Messages;

    const firstTry = (wanted: [string, FileLoader][]): Promise<Messages> =>
        Promise.all(
            wanted.map(([, load]) => load().then((module) => module.default)),
        ).then(merge);

    const retry = (wanted: [string, FileLoader][]): Promise<Messages> => {
        const fresh = Date.now().toString(36);

        return Promise.all(
            wanted.map(([path, load]) => {
                const url = urls[path];

                return url
                    ? fetchFile(`${url}?retry=${fresh}`)
                    : load().then((module) => module.default);
            }),
        ).then(merge);
    };

    return (locale, surface = 'all') => {
        const key = `${locale} ${surface}`;
        const kept = cache.get(key);

        if (kept) {
            return kept;
        }

        const wanted = filesOf(locale, surface);
        const attempt = firstTry(wanted).catch(() => retry(wanted));
        cache.set(key, attempt);
        attempt.catch(() => {
            if (cache.get(key) === attempt) {
                cache.delete(key);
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
