// A hand that shakes presses twice. When its first press closes a window, the second one falls on what lies behind it: on "Pay", on a
// link, on "Cancel". For half a second such a press does nothing. It is known where it goes down, and its click goes with it. A key and a
// click that no finger and no mouse made (a screen reader) are never held back, nor is any press after a window that a key or the page
// itself closed.
import { useLayoutEffect } from 'react';
import type { RefObject } from 'react';

const SAME_HAND_MS = 500;
const SAME_SPOT_PX = 24;
const ANY_WINDOW = '[role="dialog"], [role="alertdialog"]';

/** The last press of a finger or the mouse while a window was there; a key ends it. */
let last: { x: number; y: number; at: number } | null = null;
/** The window that this press closed. `box`: where it stood, when its whole place is kept. */
let closed: { at: number; box: DOMRect | null } | null = null;
let isHeldBack = false;
let howManyOpen = 0;
let isListening = false;

const isInside = ({ clientX, clientY }: MouseEvent, box: DOMRect | null) =>
    box !== null &&
    clientX >= box.left &&
    clientX <= box.right &&
    clientY >= box.top &&
    clientY <= box.bottom;

function onDown(event: PointerEvent) {
    const { target, clientX: x, clientY: y, timeStamp: at } = event;
    const isOnWindow =
        target instanceof Element && target.closest(ANY_WINDOW) !== null;

    isHeldBack =
        !isOnWindow &&
        closed !== null &&
        at - closed.at < SAME_HAND_MS &&
        (isInside(event, closed.box) ||
            (last !== null && Math.hypot(x - last.x, y - last.y) < SAME_SPOT_PX));

    if (isHeldBack || isOnWindow || howManyOpen > 0) {
        last = { x, y, at };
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
    for (const type of ['mousedown', 'pointerup', 'mouseup', 'click'] as const) {
        window.addEventListener(type, onRest, true);
    }
    window.addEventListener('keydown', () => (last = null), true);
}

/** `card`: the whole place of the window is kept, not only the spot of the press. For a question, whose buttons do something. */
export function useNothingBehind(
    open: boolean,
    card?: RefObject<HTMLElement | null>,
): void {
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
                    ? { at, box: card?.current?.getBoundingClientRect() ?? null }
                    : null;
        };
    }, [open, card]);
}
