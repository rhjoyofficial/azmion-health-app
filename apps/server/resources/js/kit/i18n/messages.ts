// Loads the translation files of one language (plan-WP-06 decision 14): every namespace folder
// lang/json/<namespace>/<locale>.json, merged. Vite splits them per file, so a page never ships the
// other language, and the page of an area only the words of that area (surfaces.ts).
import { loadOtherAreas } from '@/lib/other-areas';
import type { Locale, Messages } from './i18n';
import siteWords from './site-words.json';
import type { WordSurface } from './surfaces';

/** Says which word files an area loads. A visitor of the website does not carry the lists of the other areas: they come with work-areas.ts. */
async function filesOf(
    surface: WordSurface,
): Promise<(wordFile: string) => boolean> {
    if (surface === 'site') {
        return (wordFile) => siteWords.includes(wordFile);
    }

    const { surfaceLoads } = await loadOtherAreas();

    return (wordFile) => surfaceLoads(surface, wordFile);
}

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
 * A loader over a set of translation files. Each file that came is kept, so a file of two areas is
 * downloaded once, also when it came by the retry.
 * A failed file is retried once, and a failure is never kept, so the next call tries again
 * (verifier round 2, LOW 5). The retry fetches the file's built URL with a fresh `?retry=`
 * query (verifier round 3, LOW 6): a browser may keep a failed module import in its module map,
 * so importing the same chunk again could fail without asking the network.
 */
export function createMessageLoader(
    files: Record<string, FileLoader>,
    urls: Record<string, string> = {},
    fetchFile: FetchJson = fetchJson,
): (locale: Locale, surface?: WordSurface) => Promise<Messages> {
    const cache = new Map<string, Promise<Messages>>();

    const firstTry = (path: string): Promise<Messages> =>
        files[path]!().then((module) => module.default);

    const retry = (path: string): Promise<Messages> => {
        const url = urls[path];

        return url
            ? fetchFile(`${url}?retry=${Date.now().toString(36)}`)
            : firstTry(path);
    };

    const loadFile = (path: string): Promise<Messages> => {
        const kept = cache.get(path);

        if (kept) {
            return kept;
        }

        const attempt = firstTry(path).catch(() => retry(path));
        cache.set(path, attempt);
        attempt.catch(() => cache.delete(path));

        return attempt;
    };

    return async (locale, surface = 'all') => {
        const isWanted = await filesOf(surface);
        const wanted = Object.keys(files).filter((path) => {
            const [folder, file] = path.split('/').slice(-2);

            return file === `${locale}.json` && isWanted(folder!);
        });

        return Object.assign(
            {},
            ...(await Promise.all(wanted.map(loadFile))),
        ) as Messages;
    };
}

// The words of the website, and what other areas share with it. `{site-words.json}`: the build writes the names of that list here
// (vite.config.ts), because a glob takes only text that stands in the file. A visitor does not carry the list of every area.
const loadSiteMessages = createMessageLoader(
    import.meta.glob<{ default: Messages }>(
        '../../../../lang/json/{site-words.json}/*.json',
    ),
    // The built file URLs, for the retry only (a few short strings, no file is fetched up front).
    import.meta.glob<string>('../../../../lang/json/{site-words.json}/*.json', {
        query: '?url',
        import: 'default',
        eager: true,
    }),
);

export async function loadMessages(
    locale: Locale,
    surface: WordSurface = 'all',
): Promise<Messages> {
    const shared = loadSiteMessages(locale, surface);

    if (surface === 'site') {
        return shared;
    }

    const own = loadOtherAreas().then(({ loadWorkMessages }) =>
        loadWorkMessages(locale, surface),
    );

    return Object.assign({}, ...(await Promise.all([shared, own])));
}
