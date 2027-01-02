// A part of the frame that nobody needs for the first look: the menu behind a name, the words beside a folded menu. The page is shown
// without it, then it is fetched, and a stand-in that looks the same holds its place until then. Who uses it: account.tsx, sidebar.tsx.
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useSyncExternalStore,
} from 'react';
import type { RefObject } from 'react';

export type Later<T> = {
    now: () => T | null;
    /** Fetches it, once for the whole page; again when the last time failed. */
    load: () => void;
    subscribe: (listener: () => void) => () => void;
};

export function later<T>(fetchPart: () => Promise<T>): Later<T> {
    let part: T | null = null;
    let isAsked = false;
    const listeners = new Set<() => void>();

    return {
        now: () => part,
        load: () => {
            if (isAsked) {
                return;
            }

            isAsked = true;
            fetchPart().then(
                (fetched) => {
                    part = fetched;
                    listeners.forEach((listener) => listener());
                },
                () => {
                    isAsked = false;
                },
            );
        },
        subscribe: (listener) => {
            listeners.add(listener);

            return () => {
                listeners.delete(listener);
            };
        },
    };
}

/** When the browser has nothing better to do, and after two seconds in any case. Safari has no such call: at once. */
function whenIdle(work: () => void): () => void {
    if (!('requestIdleCallback' in window)) {
        work();

        return () => undefined;
    }

    const id = window.requestIdleCallback(work, { timeout: 2000 });

    return () => window.cancelIdleCallback(id);
}

const placesIn = (box: HTMLElement | null) => [
    ...(box?.querySelectorAll<HTMLElement>('a[href], button') ?? []),
];

/**
 * The part, or null while it is on its way, and the ref for an element around it. The part is another element than its stand-in, so a
 * focus that stood on the stand-in is put on the part, at the same place in the box.
 */
export function useLater<T>(
    part: Later<T>,
): [T | null, RefObject<HTMLDivElement | null>] {
    const box = useRef<HTMLDivElement>(null);
    const held = useRef(-1);
    const subscribe = useCallback(
        (listener: () => void) =>
            part.subscribe(() => {
                held.current = placesIn(box.current).indexOf(
                    document.activeElement as HTMLElement,
                );
                listener();
            }),
        [part],
    );
    const there = useSyncExternalStore(subscribe, part.now, part.now);

    useLayoutEffect(() => {
        if (there !== null && held.current >= 0) {
            placesIn(box.current)[held.current]?.focus();
            held.current = -1;
        }
    }, [there]);

    useEffect(() => whenIdle(part.load), [part]);

    return [there, box];
}
