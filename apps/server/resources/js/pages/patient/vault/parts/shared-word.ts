// The share form sends the papers, but the answer opens My shares: the page that knows it worked is
// gone when it could say so. It leaves the word here, and My shares says it once. Either can come
// first, the answer or the new page.
let left = false;
let waiting: (() => void) | null = null;

/** The papers are shared, and My shares is the page that opens. */
export function leaveSharedWord(): void {
    if (waiting) {
        waiting();
    } else {
        left = true;
    }
}

/** For the effect of My shares: `say` runs now or when the word comes; returns the clean-up. */
export function takeSharedWord(say: () => void): () => void {
    if (left) {
        left = false;
        say();
    }

    waiting = say;

    return () => {
        waiting = null;
    };
}
