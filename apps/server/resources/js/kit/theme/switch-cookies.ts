// The two switches a visitor sets in the browser, Large text and Low data (FR-WEB-06, FR-WEB-07): one
// plain cookie each (1 or 0), read by the server on every request (UiPreferences).
import { router } from '@inertiajs/react';
import type { UiPrefs } from '@/types/ui-kit';

export const LOW_DATA_COOKIE = 'dorodi_low_data';
export const LARGE_TEXT_COOKIE = 'dorodi_large_text';

type Switches = Pick<UiPrefs, 'large_text' | 'low_data'>;

/** What the visitor chose; undefined while the server's own default counts. */
function chosen(name: string): boolean | undefined {
    const cookies = document.cookie.split('; ');

    if (cookies.includes(`${name}=1`)) {
        return true;
    }

    return cookies.includes(`${name}=0`) ? false : undefined;
}

function bringUpToDate(shown: Switches) {
    const wanted: Switches = {
        large_text: chosen(LARGE_TEXT_COOKIE) ?? shown.large_text,
        low_data: chosen(LOW_DATA_COOKIE) ?? shown.low_data,
    };

    if (
        wanted.large_text === shown.large_text &&
        wanted.low_data === shown.low_data
    ) {
        return;
    }

    // At once, before the browser paints: no small text for a moment, and no web font on low data.
    router.replaceProp('prefs', (prefs: UiPrefs) => ({ ...prefs, ...wanted }));
    // Then the page as the server makes it with these choices (pictures, rows per page).
    router.reload();
}

/**
 * Back and Forward show a page as it was kept, with the switches of that moment. app.tsx starts this
 * once: when a kept page disagrees with the cookies, it is loaded again (plan-WP-10, lead decision K4).
 */
export function keepSwitchesOnBack(): void {
    router.on('navigate', ({ detail }) => {
        if (detail.type === 'history') {
            bringUpToDate(detail.page.props.prefs);
        }
    });

    // A page the browser kept whole (Back after a full load, such as the language link) tells no
    // `navigate`; what it shows stands on <html> (KitRoot).
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            const root = document.documentElement;
            bringUpToDate({
                large_text: root.classList.contains('large-text'),
                low_data: root.hasAttribute('data-low-data'),
            });
        }
    });
}
