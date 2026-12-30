// How the panels beside a call stay up to date (plan-WP-16 decision 19): they ask when they open, at every piece of news of the live line,
// and every ten seconds, so they work without that line too. One question at a time; news during a question is one more question after it.
import { useCallback, useEffect, useRef } from 'react';

const EVERY_MS = 10_000;

/** The question of the clock is no use of the login: in a call the state keeps it alive, before and after it nobody may. */
export const POLL = { 'X-Dorodi-Poll': '1' };

/** `ask` stays the same function between two renderings. The answer: ask now, and wait for it. */
export function useAskAgain(
    ask: () => Promise<void>,
    news: number,
): () => Promise<void> {
    const running = useRef<Promise<void> | null>(null);
    const isDue = useRef(false);

    const now = useCallback(async () => {
        isDue.current = true;
        running.current ??= (async () => {
            while (isDue.current) {
                isDue.current = false;
                await ask();
            }
        })().finally(() => {
            running.current = null;
        });
        await running.current;
    }, [ask]);

    useEffect(() => void now(), [now, news]);
    useEffect(() => {
        const timer = window.setInterval(() => void now(), EVERY_MS);

        return () => window.clearInterval(timer);
    }, [now]);

    return now;
}
