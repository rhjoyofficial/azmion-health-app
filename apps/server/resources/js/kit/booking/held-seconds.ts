// The seconds that are left of a time the server set, for the clock of a held booking and for the offer to a duty doctor. In a file of its
// own and without a word, so that a page that counts does not load the words of the clock.
import { useEffect, useState } from 'react';

type Start = { serverNow: string; date: number; ticks: number };

/** When this window heard each time of the server first. "Back" draws a page with its old props, and its clock goes on, not anew. */
const heard = new Map<string, Start>();

const clocks = () => ({ date: Date.now(), ticks: performance.now() });

function startAt(serverNow: string): Start {
    const start = heard.get(serverNow) ?? { serverNow, ...clocks() };

    heard.set(serverNow, start);

    return start;
}

/** For tests, where one time stands for many pages. */
export function forgetTimes(): void {
    heard.clear();
}

/** Whole seconds until `payBy`, never below 0. */
export function useHeldSeconds(payBy: string, serverNow: string): number {
    const [start, setStart] = useState(() => startAt(serverNow));
    const [now, setNow] = useState(clocks);

    // Every answer of the server sets the clock again.
    if (start.serverNow !== serverNow) {
        const next = startAt(serverNow);

        setStart(next);
        setNow(clocks());
    }

    // Two clocks: one stands still while the phone sleeps, the other jumps when somebody sets it. The later one counts.
    const passed = Math.max(0, now.date - start.date, now.ticks - start.ticks);
    const left = Math.ceil(
        (Date.parse(payBy) - Date.parse(serverNow) - passed) / 1000,
    );
    const isOver = left <= 0;

    useEffect(() => {
        if (isOver) {
            return;
        }

        const look = () => setNow(clocks());
        const timer = window.setInterval(look, 500);

        // A phone that comes out of the pocket must not show the old time, nor a page that the back button brings back as it was.
        document.addEventListener('visibilitychange', look);
        window.addEventListener('focus', look);
        window.addEventListener('pageshow', look);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', look);
            window.removeEventListener('focus', look);
            window.removeEventListener('pageshow', look);
        };
    }, [isOver]);

    return Math.max(0, left);
}
