// Ways to press a button twice as fast as it can be done, for the tests of a real browser. The last one is stricter than any hand: no
// frame and no other work of the page lies between its two presses.
import { userEvent } from 'vite-plus/test/browser/context';
import type { Locator } from 'vite-plus/test/browser/context';

export const QUICK: Record<string, (button: Locator) => Promise<void>> = {
    'with the mouse': (button) => userEvent.dblClick(button, { force: true }),
    'with Enter': async (button) => {
        (button.element() as HTMLElement).focus();
        await userEvent.keyboard('{Enter}{Enter}');
    },
    'with the space bar': async (button) => {
        (button.element() as HTMLElement).focus();
        await userEvent.keyboard('[Space][Space]');
    },
    'both in one go': async (button) => {
        const element = button.element() as HTMLElement;
        element.click();
        element.click();
        await Promise.resolve();
    },
};
