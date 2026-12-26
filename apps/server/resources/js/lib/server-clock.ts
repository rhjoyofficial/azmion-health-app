// The time of the server, for a page that lets somebody choose an end: "24 hours" must be 24 hours, also on a phone whose clock
// is a day wrong. The page brings the server's time as its prop `now`, and it is counted on from there (lib/time-gone.ts).
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useMemo } from 'react';
import { useOtherPageAtTop } from './open-at-top';
import { countFromNow } from './time-gone';

export function useServerClock(now: string): () => Date {
    const openAtTop = useOtherPageAtTop();
    const askAgain = useEffectEvent(() =>
        router.reload({
            only: ['now'],
            onSuccess: openAtTop,
            // Nobody pressed anything, so nothing is said. The old time only gives an earlier end, and the page says which.
            onHttpException: () => false,
            onNetworkError: () => false,
        }),
    );

    // The history brings the page back with the time it had when it was left.
    useEffect(
        () =>
            router.on('navigate', ({ detail }) => {
                if (detail.type === 'history') {
                    askAgain();
                }
            }),
        [],
    );

    return useMemo(() => {
        const start = Date.parse(now);
        const gone = countFromNow();

        return () => new Date(start + gone());
    }, [now]);
}
