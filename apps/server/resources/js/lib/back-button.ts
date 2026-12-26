// "Back" and "Forward" of the browser, heard before Inertia hears them. A browser calls the listeners of the window in the order
// they were added (`capture` does not help there), so this one is added when the module loads: kit-root brings it, before the app starts.
type Holder = (event: PopStateEvent) => void;

let holder: Holder | null = null;

if (typeof window !== 'undefined') {
    window.addEventListener('popstate', (event) => holder?.(event));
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
