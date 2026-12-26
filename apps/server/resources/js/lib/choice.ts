// What a person chose in a filter while the answer to it is still on its way. The next choice stands on this one, not on what the
// last answer said: two filters chosen quickly are both used, and two presses on "Day after" go two days on.
import { useState } from 'react';
import type { VisitOptions } from '@inertiajs/core';

/**
 * `shown`: what the page that is here was asked with. Gives what counts now, and a function for the visit that asks for something
 * else. When that visit ends without a new page, what the page shows counts again.
 */
export function useChoice<T>(shown: T) {
    const [asked, setAsked] = useState<{ choice: T } | null>(null);

    return {
        choice: asked === null ? shown : asked.choice,
        isAsking: asked !== null,
        ask: (choice: T, options: VisitOptions): VisitOptions => {
            const mine = { choice };

            setAsked(mine);

            return {
                ...options,
                onFinish: (visit) => {
                    options.onFinish?.(visit);
                    // A later choice has taken its place: that one counts.
                    setAsked((now) => (now === mine ? null : now));
                },
            };
        },
    };
}
