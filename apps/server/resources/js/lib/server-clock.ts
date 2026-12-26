// The time of the server, for a page that lets somebody choose an end: "24 hours" must be 24 hours, also on a phone whose clock
// is a day wrong. The page brings the server's time as its prop `now`, and it is counted on from there.
//
// It is counted with performance.now() ALONE, and that is meant: nobody can set that clock, but it may stand still while the device
// sleeps. So when in doubt this time is too early and a share ends too early, never too late. lib/time-gone.ts errs the other way,
// because it closes a page. Do not make one of the two.
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useMemo } from 'react';
import { useOtherPageAtTop } from './open-at-top';

// A function of its own: the React Compiler would keep a start that is taken inside the hook for every later `now`.
function countOnFrom(now: string): () => Date {
    const start = Date.parse(now) - performance.now();

    return () => new Date(start + performance.now());
}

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

    useEffect(() => {
        // The history brings the page back with the time it had when it was left.
        const stopNavigate = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                askAgain();
            }
        });
        // The device may have slept while nobody looked.
        const seen = () => {
            if (!document.hidden) {
                askAgain();
            }
        };
        document.addEventListener('visibilitychange', seen);

        return () => {
            stopNavigate();
            document.removeEventListener('visibilitychange', seen);
        };
    }, []);

    return useMemo(() => countOnFrom(now), [now]);
}
