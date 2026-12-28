// What the server knows about a payment, asked again and again (plan-WP-13 decision 10): every 3 seconds for 2 minutes, then slowly. The
// page never says more than the last answer. A question is no activity of the person: it does not keep the session alive.
import { useEffect, useEffectEvent, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { PaymentStateAnswer } from '@/types/payment-pages';

const QUICK_MS = 3_000;
const QUICK_FOR_MS = 120_000;
const SLOW_MS = 15_000;
/** A question that hangs is no answer. A phone that went to another app often cuts the line without a word. */
const ANSWER_MS = 10_000;
/** Whoever left the page open is told by a message; the page asks no more. */
const GIVE_UP_MS = 30 * 60_000;

/** Nothing comes after these. A payment that failed or ended may still turn out to be paid, when the bank says so late. */
const FINAL = ['paid', 'unused'];

export function usePaymentState(
    first: PaymentStateAnswer,
    url: string,
    /** The answer is another one than the page was made for, or the page is not for this person any more. */
    onChanged: () => void,
): {
    state: PaymentStateAnswer;
    /** The two minutes are over and the bank has not answered. */
    isLate: boolean;
    /** The last question got no answer: the line is dead, or the server failed. */
    isLost: boolean;
} {
    const [state, setState] = useState(first);
    const [given, setGiven] = useState(first);
    const [isLate, setIsLate] = useState(false);
    const [isLost, setIsLost] = useState(false);
    const changed = useEffectEvent(onChanged);

    // The page came anew: what it brings is younger than the last answer.
    if (given !== first) {
        setGiven(first);
        setState(first);
    }

    const { ends } = state;

    useEffect(() => {
        if (FINAL.includes(ends)) {
            return;
        }

        const began = performance.now();
        let timer = 0;
        /** The question that is out. What an older one still says is not heard. */
        let out: AbortController | null = null;
        // Also when a question is out at that moment.
        const late = window.setTimeout(
            () => setIsLate(ends === 'asking'),
            QUICK_FOR_MS,
        );
        const later = () => {
            window.clearTimeout(timer);
            const passed = performance.now() - began;
            const isQuick = ends === 'asking' && passed < QUICK_FOR_MS;

            if (!isQuick && ends === 'asking') {
                setIsLate(true);
            }
            if (passed < GIVE_UP_MS) {
                timer = window.setTimeout(
                    () => void ask(),
                    isQuick ? QUICK_MS : SLOW_MS,
                );
            }
        };
        const ask = async () => {
            // Nobody looks: the phone is in the pocket. It is asked at once when somebody looks again.
            if (document.visibilityState === 'hidden') {
                later();

                return;
            }

            const mine = new AbortController();
            out?.abort();
            out = mine;
            window.clearTimeout(timer);
            const limit = window.setTimeout(() => mine.abort(), ANSWER_MS);
            const answer = await requestJson<PaymentStateAnswer>(url, {
                method: 'GET',
                headers: { 'X-Dorodi-Poll': '1' },
                signal: mine.signal,
            });
            window.clearTimeout(limit);

            if (out !== mine) {
                return;
            }

            out = null;

            if (answer.ok) {
                setIsLost(false);
                setState(answer.data);

                if (answer.data.ends !== ends) {
                    changed();

                    return;
                }
            } else if ([401, 403, 404].includes(answer.status)) {
                // Nothing more by itself. When the page did not come anew, the next look tries again.
                changed();

                return;
            } else if (answer.status !== 429) {
                setIsLost(true);
            }

            later();
        };
        const onLook = () => {
            if (document.visibilityState === 'visible') {
                void ask();
            }
        };

        later();
        document.addEventListener('visibilitychange', onLook);
        window.addEventListener('online', onLook);
        window.addEventListener('pageshow', onLook);

        return () => {
            out?.abort();
            out = null;
            window.clearTimeout(timer);
            window.clearTimeout(late);
            document.removeEventListener('visibilitychange', onLook);
            window.removeEventListener('online', onLook);
            window.removeEventListener('pageshow', onLook);
        };
    }, [ends, url]);

    return { state, isLate: isLate && ends === 'asking', isLost };
}
