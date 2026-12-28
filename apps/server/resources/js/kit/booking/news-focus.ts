// A browser takes the focus off a button that is shut while the page waits, and off one that is gone; a busy button keeps it for as long
// as nothing is said (kit/actions/button.tsx). The reading goes on at what the page says then. Whoever has gone on to something else meanwhile stays there. Two parts of a page may have news from one press: the words
// failed, and so nothing was paid. Then the last one has it: "Pay" stands below what it saves first.
import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';

const CLOSING_WINDOW =
    '[role="dialog"][data-state="closed"], [role="alertdialog"][data-state="closed"]';

/** The boxes that took the focus: nobody pressed or typed there. */
const boxes = new WeakSet<Element>();

/** For the box of the words (`tabIndex={-1}`): it takes the focus when `news` comes or changes and nobody has gone on to something else. */
export function useFocusOnNews(
    news: string | null,
): RefObject<HTMLDivElement | null> {
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const active = document.activeElement;

        if (
            news !== null &&
            (active === null ||
                active === document.body ||
                // The button whose answer this is: it is busy until the visit is over.
                active.matches(':disabled, [aria-busy="true"]') ||
                boxes.has(active) ||
                // A window that is going away, and its button with it.
                active.closest(CLOSING_WINDOW) !== null ||
                // The line that said "on its way" is empty and hidden now, and the browser notices it later.
                (active.checkVisibility as undefined | (() => boolean))?.call(
                    active,
                ) === false)
        ) {
            box.current?.scrollIntoView?.({ block: 'nearest' });
            box.current?.focus({ preventScroll: true });

            if (box.current) {
                boxes.add(box.current);
            }
        }
    }, [news]);

    return box;
}

/**
 * For the box at the top of a page that says what became of a press far below it: every answer brings it to the top of the screen, with
 * the focus on it, also when the same words come a second time. The box stands clear of the title bar with `scroll-mt-28`.
 */
export function useAnswerAtTop(
    box: RefObject<HTMLDivElement | null>,
    isBusy: boolean,
    hasNews: boolean,
): void {
    const isAsked = useRef(false);

    useEffect(() => {
        if (isBusy) {
            isAsked.current = true;

            return;
        }

        const wasAsked = isAsked.current;
        isAsked.current = false;

        if (wasAsked && hasNews) {
            box.current?.scrollIntoView?.({ block: 'start' });
            box.current?.focus({ preventScroll: true });
        }
    }, [box, isBusy, hasNews]);
}
