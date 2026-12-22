// Which word files a page loads (plan-WP-10, lead decision K5). A visitor of the public website never
// downloads the words of the staff; every other page loads them all, as before.
// surfaces.test.ts reads the source of every page: a page of the website that uses a word of another
// file fails there. Then the file joins SITE_WORDS, or the page joins OUTSIDE_THE_SITE.
export type WordSurface = 'site' | 'all';

/** The folders of lang/json the public website uses; the server's links name words of `nav` too. */
export const SITE_WORDS: readonly string[] = [
    'common',
    'data',
    'feedback',
    'forms',
    'nav',
    'site',
];

/** They stand in the website's frame but belong to the accounts, or are leaving. */
const OUTSIDE_THE_SITE = ['website/freeze', 'website/holding'];

/** The surface of a page component, by its Inertia name ("website/home"). */
export function wordSurfaceOf(page: string): WordSurface {
    return page.startsWith('website/') && !OUTSIDE_THE_SITE.includes(page)
        ? 'site'
        : 'all';
}

export function surfaceLoads(surface: WordSurface, wordFile: string): boolean {
    return surface === 'all' || SITE_WORDS.includes(wordFile);
}
