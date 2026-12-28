// The hand of a person. The driver of a browser test presses again within 50 ms, on a page that nobody could have read yet. Where a
// window has just stood, such a press is taken for the second half of a double press and does nothing (kit/feedback/nothing-behind.ts).
import type { Locator } from 'vite-plus/test/browser/context';
import { userEvent } from 'vite-plus/test/browser/context';

const LOOKS_MS = 550;

/** One that is open, not one that fades away. */
const isInWindow = () =>
    document.querySelector(
        '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]',
    ) !== null;

let last = { at: -Infinity, wasInWindow: false };

/** Presses. When the press before closed a window, it takes the time to look at what is there now. */
export async function pressByHand(button: Locator): Promise<void> {
    const rest = last.at + LOOKS_MS - performance.now();

    if (last.wasInWindow && !isInWindow() && rest > 0) {
        await new Promise((done) => setTimeout(done, rest));
    }

    const wasInWindow = isInWindow();

    await userEvent.click(button);
    last = { at: performance.now(), wasInWindow };
}
