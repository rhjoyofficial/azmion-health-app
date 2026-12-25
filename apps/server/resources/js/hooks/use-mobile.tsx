import { useSyncExternalStore } from 'react';

const MOBILE_BREAKPOINT = 768;

const QUERY = `(max-width: ${MOBILE_BREAKPOINT - 1}px)`;

const mql =
    typeof window === 'undefined' ? undefined : window.matchMedia(QUERY);

/**
 * Each listener has a list of its own, which nobody reads. Reading `matches` after a resize but before the
 * browser has reported it uses the report up: a part that mounted in that moment left all others at the old width.
 */
function mediaQueryListener(callback: (event: MediaQueryListEvent) => void) {
    if (!mql) {
        return () => {};
    }

    const own = window.matchMedia(QUERY);
    own.addEventListener('change', callback);

    return () => {
        own.removeEventListener('change', callback);
    };
}

function isSmallerThanBreakpoint(): boolean {
    return mql?.matches ?? false;
}

function getServerSnapshot(): boolean {
    return false;
}

export function useIsMobile(): boolean {
    return useSyncExternalStore(
        mediaQueryListener,
        isSmallerThanBreakpoint,
        getServerSnapshot,
    );
}
