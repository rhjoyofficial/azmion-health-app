// A hand that shakes presses twice. When its first press closes a window, the second one falls on what lies behind it: on "Pay", on a
// link, on "Cancel". For half a second such a press does nothing. It is known where it goes down, and its click goes with it. A key and a
// click that no finger and no mouse made (a screen reader) are never held back, nor is any press after a window that a key or the page
// itself closed.
import { useLayoutEffect } from 'react';

const SAME_HAND_MS = 500;
const SAME_SPOT_PX = 24;
const ANY_WINDOW = '[role="dialog"], [role="alertdialog"]';

/** `box`: where the question stood that was pressed. Its buttons do something, so its whole place is kept, not only the spot. */
type Press = { x: number; y: number; at: number; box: DOMRect | null };

/** The last press of a finger or the mouse while a window was there; a key ends it. */
let last: Press | null = null;
/** The window that this press closed. */
let closed: { at: number; box: DOMRect | null } | null = null;
let isHeldBack = false;
let howManyOpen = 0;
let isListening = false;

const isInside = (x: number, y: number, box: DOMRect | null) =>
    box !== null &&
    x >= box.left &&
    x <= box.right &&
    y >= box.top &&
    y <= box.bottom;

function onDown(event: PointerEvent) {
    const { target, clientX: x, clientY: y, timeStamp: at } = event;
    const pressed =
        target instanceof Element ? target.closest(ANY_WINDOW) : null;

    isHeldBack =
        // A press without a place comes from no hand: some screen readers and every test without a browser.
        (x !== 0 || y !== 0) &&
        pressed === null &&
        closed !== null &&
        at - closed.at < SAME_HAND_MS &&
        (isInside(x, y, closed.box) ||
            (last !== null &&
                Math.hypot(x - last.x, y - last.y) < SAME_SPOT_PX));

    if (isHeldBack || pressed !== null || howManyOpen > 0) {
        const isQuestion = pressed?.getAttribute('role') === 'alertdialog';

        last = {
            x,
            y,
            at,
            box: isQuestion ? pressed.getBoundingClientRect() : null,
        };
    }

    if (isHeldBack) {
        // Not `preventDefault()`: the mouse would press without telling, and take the focus with it.
        event.stopPropagation();
    }
}

function onRest(event: MouseEvent) {
    if (!isHeldBack || (event.type === 'click' && event.detail === 0)) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();

    if (event.type === 'click') {
        isHeldBack = false;
    }
}

function listen() {
    if (isListening) {
        return;
    }

    isListening = true;
    // On the window, so before everything of the page, also before what listens on the document.
    window.addEventListener('pointerdown', onDown, true);

    for (const type of [
        'mousedown',
        'pointerup',
        'mouseup',
        'click',
    ] as const) {
        window.addEventListener(type, onRest, true);
    }

    window.addEventListener('keydown', () => (last = null), true);
}

/** Every window of the kit says when it is open. */
export function useNothingBehind(open: boolean): void {
    useLayoutEffect(() => {
        if (!open) {
            return;
        }

        listen();
        howManyOpen++;

        return () => {
            const at = performance.now();

            howManyOpen--;
            closed =
                last !== null && at - last.at < SAME_HAND_MS
                    ? { at, box: last.box }
                    : null;
        };
    }, [open]);
}
