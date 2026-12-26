// A page that asks for its own props again (router.reload) can be answered with another page: the sign-in page when the login is
// over. Inertia always keeps the scroll place of a reload, so that page would open as far down as the one before it. For a send of
// the person see lib/next-page.ts.
import { usePage } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';

/** Gives a function for `onSuccess` of a reload. */
export function useOtherPageAtTop(): (page: Page) => void {
    const { component } = usePage();

    return (page) => {
        if (page.component !== component) {
            window.scrollTo(0, 0);
        }
    };
}
