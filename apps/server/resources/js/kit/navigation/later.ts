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

const DOWN = ['pointerdown', 'keydown'];
const UP = ['pointerup', 'pointercancel', 'keyup', 'blur'];
/** After letting go the click still has to come: a phone sends it a moment later. */
const CLICK_COMES = 100;

/** Follows whether a finger, a mouse button or a key is down. */
function watchPress() {
    let isDown = false;
    let waiting: (() => void) | null = null;
    let timer = 0;
    const down = () => {
        window.clearTimeout(timer);
        isDown = true;
    };
    const up = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => {
            isDown = false;
            const work = waiting;
            waiting = null;
            work?.();
        }, CLICK_COMES);
    };

    return {
        start: () => {
            DOWN.forEach((type) => window.addEventListener(type, down, true));
            UP.forEach((type) => window.addEventListener(type, up, true));
        },
        stop: () => {
            window.clearTimeout(timer);
            isDown = false;
            DOWN.forEach((type) =>
                window.removeEventListener(type, down, true),
            );
            UP.forEach((type) => window.removeEventListener(type, up, true));

            const work = waiting;
            waiting = null;
            work?.();
        },
        /** At once, or when the press that is being made is over. */
        after: (work: () => void) => {
            if (isDown) {
                waiting = work;
            } else {
                work();
            }
        },
    };
}

export function later<T>(fetchPart: () => Promise<T>): Later<T> {
    let part: T | null = null;
    let isAsked = false;
    const listeners = new Set<() => void>();
    // The stand-in is swapped for the part: between down and up that would lose the press.
    const press = watchPress();

    return {
        now: () => part,
        load: () => {
            if (isAsked) {
                return;
            }

            isAsked = true;
            fetchPart().then(
                (fetched) =>
                    press.after(() => {
                        part = fetched;
                        press.stop();
                        listeners.forEach((listener) => listener());
                    }),
                () => {
                    isAsked = false;
                },
            );
        },
        subscribe: (listener) => {
            if (listeners.size === 0 && part === null) {
                press.start();
            }

            listeners.add(listener);

            return () => {
                listeners.delete(listener);

                // Nobody shows the stand-in any more: a part that waited for the end of a press is taken now.
                if (listeners.size === 0 && part === null) {
                    press.stop();
                }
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
