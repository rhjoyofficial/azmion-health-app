// "Back" of the browser shows a page as it was left: Inertia draws it from the history, or the browser keeps the whole page alive while
// the bank has its turn. The sum, the time and what became of a payment may be old then, so a page about money asks the server again.
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent } from 'react';

/** The browser itself went back to this document, so nothing of the time before it is remembered here. */
export function isDocumentOfBack(): boolean {
    const [entry] = performance.getEntriesByType?.('navigation') ?? [];

    return (
        (entry as PerformanceNavigationTiming | undefined)?.type ===
        'back_forward'
    );
}

export function useCameBack(onBack: () => void): void {
    const cameBack = useEffectEvent(onBack);

    useEffect(() => {
        const onShown = ({ persisted }: PageTransitionEvent) => {
            if (persisted) {
                cameBack();
            }
        };
        const stop = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                cameBack();
            }
        });

        window.addEventListener('pageshow', onShown);

        return () => {
            stop();
            window.removeEventListener('pageshow', onShown);
        };
    }, []);
}
