// The events that Inertia sends to the document around a write, for the tests whose router is a mock: who listens to them hears the
// same as with the real one (start, then success or error with the page, then finish).
import type { Page } from '@inertiajs/core';

let visits = 0;

const say = (name: string, detail: unknown) =>
    document.dispatchEvent(new CustomEvent(`inertia:${name}`, { detail }));

/** One visit from start to finish. `inBetween` is what the page does with the answer: its new props, the callbacks of the sender. */
export function playVisit({
    method = 'post',
    props = {},
    inBetween,
}: {
    method?: string;
    /** The props of the page that comes back; `null`: no page came (a dead line). */
    props?: Record<string, unknown> | null;
    inBetween?: () => void;
}): void {
    visits += 1;
    const visit = { id: `visit-${visits}`, method };
    say('start', { visit });

    if (props !== null) {
        const page = { props: { errors: {}, ...props } } as unknown as Page;
        const isRefused = Object.keys(page.props.errors).length > 0;
        say(isRefused ? 'error' : 'success', { page, visitId: visit.id });
    }

    inBetween?.();
    say('finish', { visit });
}
