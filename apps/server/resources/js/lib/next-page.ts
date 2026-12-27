// Where the answer of a send opens. The same page comes back: it keeps its place, so the answer is seen beside the button that
// asked for it. Another page comes: it opens at its top, as a page does that a link opens, and the focus goes to its heading.
// `preserveScroll: true` keeps the place for both, and then an emergency page opens with "Call 999" above the screen.
import { usePage } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { useCallback } from 'react';
import { focusHeading } from './heading-focus';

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
