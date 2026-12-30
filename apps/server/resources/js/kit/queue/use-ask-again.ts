// A page of "a doctor now" asks the server again every ten seconds, and at once when the live line, the network or the person comes back
// (plan-WP-12 decision 44). Only the parts named are asked for, and an answer that does not come takes nothing off the page.
//
// Whoever waits for a doctor touches nothing, so the question keeps them signed in: for an hour after the last touch and no longer
// (lib/page-activity.ts).
import { router } from '@inertiajs/react';
import {
    useCallback,
    useEffect,
    useEffectEvent,
    useRef,
    useState,
} from 'react';
import { workWithoutVisit } from '@/lib/page-activity';

export const ASK_EVERY_MS = 10_000;

export function useAskAgain(
    parts: string[],
    /** `false`: it is over, or a write of this page is on its way. */
    isAsking: boolean,
): {
    /** The last question got no answer. */
    isLost: boolean;
    /** The live line says that something changed. */
    news: () => void;
} {
    const [isLost, setIsLost] = useState(false);
    /** Counts what must be asked for at once. */
    const [due, setDue] = useState(0);
    const news = useCallback(() => setDue((count) => count + 1), []);
    const isOut = useRef(false);
    /** News came while a question was out: its answer may be older than the news. */
    const isDue = useRef(false);

    const ask = useEffectEvent(() => {
        if (!isAsking) {
            return;
        }
        if (isOut.current) {
            isDue.current = true;

            return;
        }

        const work = workWithoutVisit();
        isOut.current = true;
        router.reload({
            only: parts,
            headers: work.headers,
            onSuccess: () => {
                setIsLost(false);
                work.taken();
            },
            onHttpException: () => {
                setIsLost(true);

                return false;
            },
            onNetworkError: () => {
                setIsLost(true);

                return false;
            },
            onFinish: () => {
                isOut.current = false;

                if (isDue.current) {
                    isDue.current = false;
                    news();
                }
            },
        });
    });

    useEffect(() => {
        if (!isAsking) {
            return;
        }

        const onLook = () => {
            if (document.visibilityState === 'visible') {
                ask();
            }
        };
        // A phone in the pocket is told by the live line and by a notice, and is asked at once when somebody looks again.
        const timer = window.setInterval(onLook, ASK_EVERY_MS);

        document.addEventListener('visibilitychange', onLook);
        window.addEventListener('online', onLook);
        window.addEventListener('pageshow', onLook);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onLook);
            window.removeEventListener('online', onLook);
            window.removeEventListener('pageshow', onLook);
        };
    }, [isAsking]);

    useEffect(() => {
        if (due > 0) {
            ask();
        }
    }, [due]);

    return { isLost, news };
}
