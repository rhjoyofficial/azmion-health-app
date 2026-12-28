// The focus of a page that was not opened by the browser itself. A file of its own: the website needs no more than this.
import { useEffect } from 'react';

export function focusHeading(): void {
    const heading = document.querySelector<HTMLElement>('h1');

    // A page that put the focus somewhere itself (the first field of a sign-in) knows better.
    if (heading === null || document.activeElement !== document.body) {
        return;
    }

    heading.tabIndex = -1;
    heading.focus({ preventScroll: true });
}

/** The browser opened this page itself: its focus is where it always is. */
let isFirstPage = true;

/**
 * For the frame of a page: SkipLink calls it, which every frame begins with. A plain link is gone with its page and leaves the focus
 * on nothing: a screen reader is silent, and Tab begins with the menu. So the next page has it on its heading, unless it put it
 * somewhere itself.
 */
export function useFocusOnHeading(): void {
    useEffect(() => {
        if (isFirstPage) {
            isFirstPage = false;
        } else {
            focusHeading();
        }
    }, []);
}
