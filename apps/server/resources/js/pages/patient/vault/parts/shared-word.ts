// A form sends something and its answer opens another page: the page that knows it worked is gone when it
// could say so. It leaves the word here, and the new page says it once: My shares after sharing, the
// page of a paper after adding it. Either can come first, the answer or the new page.
function word() {
    let left = false;
    let waiting: (() => void) | null = null;

    return {
        /** It worked, and the page that says so is the one that opens. */
        leave: (): void => {
            if (waiting) {
                waiting();
            } else {
                left = true;
            }
        },

        /** For an effect of the new page: `say` runs now or when the word comes; returns the clean-up. */
        take: (say: () => void): (() => void) => {
            if (left) {
                left = false;
                say();
            }

            waiting = say;

            return () => {
                waiting = null;
            };
        },
    };
}

export const { leave: leaveSharedWord, take: takeSharedWord } = word();
export const { leave: leaveAddedWord, take: takeAddedWord } = word();
