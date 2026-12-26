// A browser takes the focus off a button that is shut while the page waits, and off one that is gone. The reading goes on at what the
// page says then. Whoever has gone on to something else meanwhile stays there.
import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';

/** For the box of the words (`tabIndex={-1}`): it takes the focus when `news` comes or changes and the focus stands nowhere. */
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
                active.matches(':disabled'))
        ) {
            box.current?.scrollIntoView?.({ block: 'nearest' });
            box.current?.focus({ preventScroll: true });
        }
    }, [news]);

    return box;
}
