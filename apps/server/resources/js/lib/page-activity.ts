// Whether work that goes on without a visit may keep the page signed in (plan-WP-23 decision 1, plan-WP-07 R28).
//
// The server counts a call as activity unless it carries `X-Dorodi-Poll`; the page has a clock of its own
// (session-timeout-dialog). Both must hear the same, so one place decides for both.

/**
 * A film can be on its way for hours. On a shared computer in a chamber the papers of patients must not stay open that long
 * behind somebody who has walked away; an hour is enough to look after something else and come back.
 */
const UNTOUCHED_MS = 60 * 60_000;

/** The clock of the page starts again. Only workWithoutVisit() says it. */
export const ACTIVITY_EVENT = 'dorodi:activity';

/** The session is over: work that goes on without a visit stops. */
export const SIGNED_OUT_EVENT = 'dorodi:signed-out';

// Somebody has opened the page, so it starts as touched. Moving a mouse is left out: a mouse can move by itself.
let touchedAt = Date.now();

if (typeof window !== 'undefined') {
    for (const touch of ['keydown', 'pointerdown', 'touchstart', 'wheel']) {
        // In the capture phase: also a touch that an element keeps to itself.
        window.addEventListener(
            touch,
            () => {
                touchedAt = Date.now();
            },
            { capture: true, passive: true },
        );
    }
}

/**
 * Asked once before each call of such work: `headers` go with the call, `taken()` is said when the server has answered that it
 * took it. What the server was told holds here too, also when somebody touches the page in between.
 */
export function workWithoutVisit(): {
    headers: Record<string, string>;
    taken: () => void;
} {
    const isActivity = Date.now() - touchedAt < UNTOUCHED_MS;

    return {
        headers: isActivity ? {} : { 'X-Dorodi-Poll': '1' },
        taken: () => {
            if (isActivity) {
                window.dispatchEvent(new Event(ACTIVITY_EVENT));
            }
        },
    };
}
