// Screenshot helpers of `pnpm test:browser` for the WP-09 admin rounds (plan-WP-09 step 5), the
// method of WP-07's auth.browser.test.tsx: the page must fit its width (no sideways scroll; a wide
// table may scroll inside its own region), then the viewport grows to the page height and one
// full-page PNG goes to the work package's evidence folder (`KIT_RECORD_EVIDENCE=1`) or to
// node_modules/.cache (a normal run).
import { expect } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { kitCommands } from './browser-setup';

/** The innermost elements that reach past the right edge (named in a failure). */
export function pastTheEdge(): string[] {
    const edge = document.documentElement.clientWidth + 0.5;
    // A wide table inside its own sideways scroll region is allowed: the region fits, its
    // content scrolls.
    const inScroller = (element: HTMLElement) => {
        for (
            let parent = element.parentElement;
            parent && parent !== document.body;
            parent = parent.parentElement
        ) {
            const overflow = getComputedStyle(parent).overflowX;

            if (overflow === 'auto' || overflow === 'scroll') {
                return parent.getBoundingClientRect().right <= edge;
            }
        }

        return false;
    };
    const past = [...document.body.querySelectorAll<HTMLElement>('*')].filter(
        (element) =>
            element.getBoundingClientRect().right > edge &&
            !inScroller(element),
    );

    return past
        .filter(
            (element) =>
                !past.some(
                    (other) => other !== element && element.contains(other),
                ),
        )
        .map(
            (element) =>
                `${element.tagName.toLowerCase()} "${element.textContent?.slice(0, 40) ?? ''}" right=${Math.round(element.getBoundingClientRect().right)}`,
        );
}

/** Fails when anything reaches past the right edge or the page scrolls sideways. */
export function expectFits(width: number): void {
    expect(pastTheEdge()).toEqual([]);
    expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width);
}

/**
 * A full-page shot: the viewport grows to the page height (at least 900, the admin frame of
 * spec/06), then the PNG is written as evidence of the work package.
 */
export async function shoot(
    name: string,
    width: number,
    folder: 'wp-07' | 'wp-09' | 'wp-18' | 'wp-23',
): Promise<void> {
    let height = 0;

    for (let round = 0; round < 3; round++) {
        const next = Math.max(
            900,
            Math.ceil(document.documentElement.scrollHeight),
        );

        if (next === height) {
            break;
        }

        height = next;
        await page.viewport(width, height);
        await expect.poll(() => window.innerHeight).toBe(height);
    }

    const png = await page.screenshot({ base64: true, save: false });
    await kitCommands.writeEvidence(name, png, 'base64', folder);
}

/** Buttons, links and boxes of the page itself that are smaller than a finger. A box to tick or choose is pressed by its whole line. */
export function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button:not([role=radio], [role=checkbox]), main a[href], main select, main input:not([type=radio], [type=checkbox])',
    );

    return [...targets]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 1 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
}
