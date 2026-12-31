// The lists of the pages and words of the areas behind the website (work-areas.ts) are no part of the first script.
import { router } from '@inertiajs/react';

/** Nothing is kept here when it fails: the page before stays, the message says so, and the next press asks again. */
export const loadOtherAreas = () => import('@/work-areas');

/** The addresses of the website begin with its language; the bare address leads there. */
const WEBSITE = /^\/(?:(?:bn|en)(?:\/|$)|$)/;

/** Called once, by app.tsx: on the way out of the website the list is asked for together with the page, not after it. */
export function loadOtherAreasOnTheWay(): void {
    router.on('start', ({ detail: { visit } }) => {
        // A switch of the website (language, low data) saves with a POST and stays where it is.
        if (visit.method === 'get' && !WEBSITE.test(visit.url.pathname)) {
            // The visit asks for it too, and that one tells when it fails.
            loadOtherAreas()
                .then(({ loadListOfAddress }) =>
                    loadListOfAddress(visit.url.pathname),
                )
                .catch(() => undefined);
        }
    });
}
