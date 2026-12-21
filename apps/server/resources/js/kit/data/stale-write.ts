// A stale save (plan-WP-09 decision 53, kit README "A stale save on a form"): the server answers 409
// with X-Inertia-Redirect, and the Inertia client visits the page again with the options of the
// write that was refused (Inertia 3.11 core, Response.handleNonInertiaResponse). A plain
// `preserveState: true` would then keep the ticks and typing of the old page over the fresh values.
// Give a write that sends a version this function instead: Inertia calls it with the page that came
// back and starts the page again from its props only when that page says the save was stale.
import type { Page } from '@inertiajs/core';

/** The `preserveState` of a write: keep the page, except when it comes back as a stale save. */
export function keepUnlessStale(page: Page): boolean {
    const errors = (page.props as { errors?: Record<string, unknown> }).errors;

    return errors?.stale_write === undefined;
}
