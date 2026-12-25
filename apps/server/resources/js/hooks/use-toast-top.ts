// Where a toast begins on a phone: under the real lower edge of the bar of the page. The bar has no
// fixed height (a title of one or two lines, large text, the strip "SAMPLE DATA" above it until the
// page is scrolled), so it is measured, and only while a toast is there.
import { useEffect, useState } from 'react';
import { useSonner } from 'sonner';

/** Between the edge above and the toast. */
const GAP = 8;

/** On a page without a bar. */
const NO_BAR = 16;

function measure(): number {
    // A sheet comes from below and leaves the top of the window free. The bar is behind its scrim
    // then, so the toast goes up there and not over the title of the sheet.
    if (document.querySelector('[data-sheet-scrim][data-state="open"]')) {
        return GAP;
    }

    // Every layout has one <header>, and it is the first of the page.
    const bar = document.querySelector('header');

    return Math.max(
        NO_BAR,
        Math.ceil(bar?.getBoundingClientRect().bottom ?? 0) + GAP,
    );
}

export function useToastTop(isMobile: boolean): number {
    const { toasts } = useSonner();
    const watching = isMobile && toasts.length > 0;
    const [top, setTop] = useState(NO_BAR);

    useEffect(() => {
        if (!watching) {
            return;
        }

        const look = () => setTop(measure());
        look();
        // The next page, a sheet, another title: all of them change the document.
        const changes = new MutationObserver(look);
        changes.observe(document.body, {
            childList: true,
            characterData: true,
            subtree: true,
        });
        window.addEventListener('scroll', look, { passive: true });
        window.addEventListener('resize', look);

        return () => {
            changes.disconnect();
            window.removeEventListener('scroll', look);
            window.removeEventListener('resize', look);
        };
    }, [watching]);

    return top;
}
