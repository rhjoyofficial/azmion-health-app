// "Back" and "Forward" of the browser, heard before Inertia hears them. A browser calls the listeners of the window in the order
// they were added (`capture` does not help there), so this one is added when the module loads: kit-root brings it, before the app starts.
type Holder = (event: PopStateEvent) => void;

let holder: Holder | null = null;
const watchers = new Set<() => void>();

if (typeof window !== 'undefined') {
    window.addEventListener('popstate', (event) => {
        watchers.forEach((watcher) => watcher());
        holder?.(event);
    });
}

/** Hears every one of them, also those that are held. The answer stops it. */
export function onBackButton(watcher: () => void): () => void {
    watchers.add(watcher);

    return () => {
        watchers.delete(watcher);
    };
}

/** `hold` may call stopImmediatePropagation(): then Inertia draws nothing. One page at a time; the answer lets go. */
export function holdBackButton(hold: Holder): () => void {
    holder = hold;

    return () => {
        if (holder === hold) {
            holder = null;
        }
    };
}
