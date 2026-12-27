// Where the answer of a send opens. The same page comes back: it keeps its place, so the answer is seen beside the button that
// asked for it. Another page comes: it opens at its top, as a page does that a link opens, and the focus goes to its heading.
// `preserveScroll: true` keeps the place for both, and then an emergency page opens with "Call 999" above the screen.
import { usePage } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { useCallback, useEffect } from 'react';

function focusHeading(): void {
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
 * For the frame of a page. A plain link is gone with its page and leaves the focus on nothing: a screen reader is silent, and Tab begins
 * with the menu. So the next page has it on its heading, unless it put it somewhere itself.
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

/** Gives a function that adds the place to the options of a visit. For every send whose answer may be another page. */
export function useNextPage(): (options?: VisitOptions) => VisitOptions {
    const { component, props } = usePage();
    // A page with steps shows one of them, and the next one is a page to whoever reads it.
    const { step } = props;

    return useCallback(
        (options = {}) => {
            let isOther = false;

            return {
                ...options,
                preserveScroll: (page) => {
                    isOther =
                        page.component !== component ||
                        page.props.step !== step;

                    return !isOther;
                },
                onFinish: (visit) => {
                    options.onFinish?.(visit);

                    if (isOther) {
                        focusHeading();
                    }
                },
            };
        },
        [component, step],
    );
}
