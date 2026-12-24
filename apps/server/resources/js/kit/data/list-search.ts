// The search word of a list (plan-WP-18 decision 21, trap 16). A word can name an illness, so it
// travels only in the request header X-Dorodi-Search: never in the address, the history state, the
// browser storage or an error. Between two pages of one visit it lives here, in memory: a reload
// forgets it, and so does opening the list again by a link.

/** The one option the list hooks take: no other header can be asked for. */
export type SearchHeader = { headers?: { 'X-Dorodi-Search': string } };

/** The word as it is sent: no space around it, no half character (encodeURIComponent throws on it). */
export function cleanWord(word: string): string {
    return word.replace(/\p{Cs}/gu, '').trim();
}

/** The visit option that carries the word, percent-encoded UTF-8; nothing at all for no word. */
export function searchHeaders(word: string | undefined): SearchHeader {
    const clean = cleanWord(word ?? '');

    return clean === ''
        ? {}
        : { headers: { 'X-Dorodi-Search': encodeURIComponent(clean) } };
}

const words = new Map<string, string>();

/** The word this list was left with, for Back. */
export function rememberedWord(list: string): string {
    return words.get(list) ?? '';
}

export function rememberWord(list: string, word: string): void {
    if (word === '') {
        words.delete(list);
    } else {
        words.set(list, word);
    }
}

let firstList = true;

/**
 * Whether the browser itself went back to this document and this is its first searching list. Then
 * Inertia shows rows from the history, and the word that found them is gone. True once at most.
 */
export function cameBackToDocument(): boolean {
    const first = firstList;
    firstList = false;

    if (!first || typeof performance.getEntriesByType !== 'function') {
        return false;
    }

    const [entry] = performance.getEntriesByType('navigation');

    return (
        (entry as PerformanceNavigationTiming | undefined)?.type ===
        'back_forward'
    );
}
