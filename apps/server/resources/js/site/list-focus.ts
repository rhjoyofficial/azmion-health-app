// The focus of a list whose next state is another page (the doctors, the videos). Inertia then mounts the page
// again: the pressed chip or link is gone and the focus falls to the top. The page that comes in puts it on
// the list, so a keyboard goes on from there and a screen reader says that the list has come.
import { useCallback, useEffect, useRef } from 'react';

/** A visit of a list is on its way. Outside React: the page that asked is not the one that arrives. */
let onItsWay = false;

export function useListFocus<T extends HTMLElement>() {
    const target = useRef<T>(null);
    // The page stands where Inertia scrolled it.
    const focus = useCallback(
        () => target.current?.focus({ preventScroll: true }),
        [],
    );

    useEffect(() => {
        if (onItsWay) {
            onItsWay = false;
            focus();
        }
    }, [focus]);

    return {
        /** Goes on what heads the list, with `tabIndex={-1}`. */
        target,
        asked: () => {
            onItsWay = true;
        },
        cancelled: () => {
            onItsWay = false;
        },
        /** The page stays, with its words in place of the list. */
        failed: () => {
            onItsWay = false;
            focus();
        },
    };
}
