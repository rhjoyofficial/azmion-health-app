// A stale save (plan-WP-09 decision 53, kit README "A stale save on a form"): the server answers 409
// with X-Inertia-Redirect, and the Inertia client visits the page again with the options of the
// write that was refused (Inertia 3.11 core, Response.handleNonInertiaResponse). A plain
// `preserveState: true` would then keep the ticks and typing of the old page over the fresh values.
// Give a write that sends a version this function instead: Inertia calls it with the page that came
// back and starts the page again from its props only when that page says the save was stale.
import type { Errors, Page } from '@inertiajs/core';

/**
 * The key of a write that was not done because the page was open too long (419, ErrorPages.php). It has no
 * words: the toast of the server says it. It is an error so that no page takes the answer for a save.
 */
const EXPIRED = 'expired';

/** Whether nothing was done because the page was open too long. */
export function isExpired(errors: Record<string, unknown>): boolean {
    return EXPIRED in errors;
}

/**
 * For the `onError` of a write whose page closes its window, or empties a field, after a refusal: a page
 * that was open too long refused nothing, so the window stays with all that was typed in it.
 */
export function unlessExpired(
    refused?: (errors: Errors) => void,
): (errors: Errors) => void {
    return (errors) => (isExpired(errors) ? undefined : refused?.(errors));
}

/** Whether a form can stay open after a refusal: it shows every error itself, or there is none to show. */
export function staysInForm(
    errors: Record<string, unknown>,
    fields: readonly string[],
): boolean {
    return Object.keys(errors).every(
        (key) => key === EXPIRED || fields.includes(key),
    );
}

/** The `preserveState` of a write: keep the page, except when it comes back as a stale save. */
export function keepUnlessStale(page: Page): boolean {
    const errors = (page.props as { errors?: Record<string, unknown> }).errors;

    return errors?.stale_write === undefined;
}
