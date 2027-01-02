// Keeps the pages of the duty desk fresh (plan-WP-12 decision 44): asked again every ten seconds, at once when the live line says so
// and when somebody comes back to the page. The live line only makes it quicker. A question that hangs is dropped, and after two
// questions without an answer the page says so: a doctor who looks at an old page would miss a patient.
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

/** What the console shows of the dangerous values. A page that asks again names these too, or they stay as they were. */
export const ALERT_PARTS = ['dutyAlerts', 'menuCounts'];

const EVERY_MS = 10_000;
const HANGS_MS = 8_000;
const BURST_MS = 200;
const LOST_AFTER = 2;

export function useFresh(only: string[], whenHidden: boolean) {
    const [failed, setFailed] = useState(0);
    const asking = useRef<{ end: () => void }>(undefined);
    const burst = useRef<ReturnType<typeof setTimeout>>(undefined);
    const isLeft = useRef(false);
    const parts = useRef(only);

    /** A write begins: the answer to an older question must not draw the page of before over it. */
    const drop = useCallback(() => {
        asking.current?.end();
        asking.current = undefined;
    }, []);

    const ask = useCallback(() => {
        if (isLeft.current || asking.current) {
            return;
        }

        let cancel = () => {};
        let isDone = false;
        const end = (isLost: boolean) => {
            if (isDone) {
                return;
            }

            isDone = true;
            clearTimeout(limit);

            if (asking.current === question) {
                asking.current = undefined;
            }

            if (isLost) {
                setFailed((count) => count + 1);
            }
        };
        const question = {
            end: () => {
                end(false);
                cancel();
            },
        };
        const limit = setTimeout(() => {
            end(true);
            cancel();
        }, HANGS_MS);
        const lost = () => {
            end(true);

            return false as const;
        };
        asking.current = question;
        router.reload({
            only: parts.current,
            // The page asks, not the person: it is no activity and keeps nobody signed in (IdleTimeout).
            headers: { 'X-Dorodi-Poll': '1' },
            onCancelToken: (token) => {
                cancel = token.cancel;
            },
            onSuccess: () => {
                end(false);
                setFailed(0);
            },
            onHttpException: lost,
            onNetworkError: lost,
            onFinish: () => end(false),
        });
    }, []);

    /** Several words of the live line at one moment are one question. */
    const news = useCallback(() => {
        clearTimeout(burst.current);
        burst.current = setTimeout(ask, BURST_MS);
    }, [ask]);

    useEffect(() => {
        isLeft.current = false;
        const clock = window.setInterval(() => {
            if (whenHidden || !document.hidden) {
                ask();
            }
        }, EVERY_MS);
        const comeBack = () => {
            if (!document.hidden) {
                ask();
            }
        };
        document.addEventListener('visibilitychange', comeBack);
        // The history brings an old page back without asking anybody.
        const stop = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                ask();
            }
        });

        return () => {
            isLeft.current = true;
            window.clearInterval(clock);
            clearTimeout(burst.current);
            document.removeEventListener('visibilitychange', comeBack);
            stop();
            drop();
        };
    }, [ask, drop, whenHidden]);

    return { ask, news, drop, isStale: failed >= LOST_AFTER };
}
