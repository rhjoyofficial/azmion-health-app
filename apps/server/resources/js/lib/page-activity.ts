// Whether work that goes on without a visit may keep the page signed in (plan-WP-23 decision 1, plan-WP-07 R28).
//
// The server counts a call as activity unless it carries `X-Dorodi-Poll`; the page has a clock of its own
// (session-timeout-dialog). Both must hear the same, so one place decides for both.

/**
 * A film can be on its way for hours. On a shared computer in a chamber the papers of patients must not stay open that long
 * behind somebody who has walked away; an hour is enough to look after something else and come back.
 */
const UNTOUCHED_MS = 60 * 60_000;

/** The clock of the page starts again. Only workWithoutVisit() and talksInACall() say it. */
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

const workers = new Set<() => void>();
/** The page on which something was typed or chosen last. */
let changedOn: string | null = null;
let holding = 0;

/** What is chosen without a field of the browser: the ticks, choices and lists of the kit are buttons. */
const CHOICES =
    '[role="checkbox"], [role="radio"], [role="switch"], [role="option"]';

function fieldWork() {
    changedOn = window.location.pathname;
    workers.forEach((worker) => worker());
}

if (typeof window !== 'undefined') {
    for (const change of ['input', 'change']) {
        window.addEventListener(change, fieldWork, {
            capture: true,
            passive: true,
        });
    }

    window.addEventListener(
        'click',
        ({ target }) => {
            if (target instanceof Element && target.closest(CHOICES)) {
                fieldWork();
            }
        },
        { capture: true, passive: true },
    );
}

/** Hears every letter, tick, choice and file. The answer stops it. */
export function onFieldWork(worker: () => void): () => void {
    workers.add(worker);

    return () => {
        workers.delete(worker);
    };
}

/** A page is opened, or opened anew: what was typed at this address before is not on it. */
export function openedAnew(): void {
    changedOn = null;
}

/** For a page that knows of something that is nowhere else and is no field, a recording for example. The answer ends it. */
export function holdUnsaved(): () => void {
    let isHeld = true;
    holding += 1;

    return () => {
        holding -= isHeld ? 1 : 0;
        isHeld = false;
    };
}

/**
 * Whether this page may hold something that is nowhere else. It says yes also after a save, and for a word in a search box: whoever
 * asks may only do what does no harm then (it keeps the page and offers the sign-in in a new tab).
 */
export const hasUnsaved = (): boolean =>
    holding > 0 || changedOn === window.location.pathname;

/** The pages that keep themselves when the sign-in page comes, and say so in their own place. */
let keepers = 0;

export const keepsItself = (): boolean => keepers > 0;

/** For one visit of such a page. The answer ends it. */
export function keepMyself(): () => void {
    keepers += 1;

    return () => {
        keepers -= 1;
    };
}

/** Where the person of this page signs in. */
export function signInAddress(): string {
    const [, area = ''] = window.location.pathname.split('/');

    // The page of a health worker stands on the surface of our people.
    const surface = area === 'hw' ? 'admin' : area;

    return `/${['console', 'admin'].includes(surface) ? surface : 'app'}/sign-in`;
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

/**
 * Whoever talks in a call uses the page, also when nobody touches it for an hour (plan-WP-16 decision 18). The server says that they are
 * in the room; the question it answered carried no `X-Dorodi-Poll`, so both clocks start again together.
 */
export function talksInACall(): void {
    window.dispatchEvent(new Event(ACTIVITY_EVENT));
}
