// The search word of a list (plan-WP-18 decision 21, trap 16). A word can name an illness, so it
// travels only in the request header X-Dorodi-Search: never in the address, the history state, the
// browser storage or an error. Between two pages of one visit it lives here, in memory: a reload
// forgets it, and so does opening the list again by a link. It belongs to the signed-in person: the
// first page of somebody else, or of nobody, ends every word (two adults can share one phone).
import { router } from '@inertiajs/react';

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
/** Whose words these are. */
let owner: string | null = null;
let watching = false;

/** The id of the signed-in person in the shared props of a page (SharedUiProps), or null. */
export function viewerOf(props: object): string | null {
    const auth = (props as { auth?: { user?: { id?: unknown } | null } }).auth;
    const id = auth?.user?.id;

    return typeof id === 'string' ? id : null;
}

function handOver(viewer: string | null): void {
    if (viewer !== owner) {
        words.clear();
        owner = viewer;
    }
}

/** The word this person left this list with, for Back. */
export function rememberedWord(viewer: string | null, list: string): string {
    return viewer !== null && viewer === owner ? (words.get(list) ?? '') : '';
}

export function rememberWord(
    viewer: string | null,
    list: string,
    word: string,
): void {
    handOver(viewer);

    if (viewer !== null && word !== '' && !watching) {
        watching = true;
        // For the whole life of the document: a sign-out leaves no list behind that could look.
        router.on('navigate', (event) =>
            handOver(viewerOf(event.detail.page.props)),
        );
    }

    if (viewer === null || word === '') {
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
