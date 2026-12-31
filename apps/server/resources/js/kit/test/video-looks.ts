// What the browser tests of the video pages share (plan-WP-23, 23a): a picture that needs no server, and the size of what is pressed.
import { expect } from 'vite-plus/test';

/** A cover of 16:9, drawn here: the address of a real one asks the server. */
export const COVER =
    'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 9"%3E%3Crect width="16" height="9" fill="%23557788"/%3E%3Ccircle cx="11" cy="4" r="2" fill="%23ddccaa"/%3E%3C/svg%3E';

const TOUCH = 44;
const PRESSED =
    'a[href], button, select, textarea, input:not([type="hidden"]), [role="checkbox"], [role="switch"]';

/** Whatever is pressed on the page or in a dialog is 44 px high, the row of a tick or a switch counted (kit Checkbox, Switch). */
export function expectTouchSize(): void {
    const places = document.querySelectorAll('main, [role$="dialog"]');
    const small = [...places]
        .flatMap((place) => [...place.querySelectorAll<HTMLElement>(PRESSED)])
        .filter((element) => element.checkVisibility())
        // The hidden box a form control carries for the browser.
        .filter((element) => element.closest('[aria-hidden="true"]') === null)
        // The link of a card: the whole card is pressed.
        .filter(
            (element) =>
                getComputedStyle(element, '::after').position !== 'absolute',
        )
        .map((element) => {
            const row = /^(checkbox|switch)$/.test(
                element.getAttribute('role') ?? '',
            )
                ? element.closest('.min-h-touch')
                : null;

            return {
                height: (row ?? element).getBoundingClientRect().height,
                name:
                    element.getAttribute('aria-label') ??
                    element.textContent?.slice(0, 40) ??
                    element.id,
            };
        })
        .filter(({ height }) => height < TOUCH - 0.5);

    expect(small).toEqual([]);
}
