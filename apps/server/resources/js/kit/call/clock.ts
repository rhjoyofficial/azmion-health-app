// The clock of a call: it runs by the time the server said last (`state.now`), never by the clock of the phone.
import { useEffect, useState } from 'react';

const ticks = () => performance.now();

/** Milliseconds of the server's time, new every second and with every answer. */
export function useServerNow(serverNow: string): number {
    const [heard, setHeard] = useState(() => ({ serverNow, at: ticks() }));
    const [now, setNow] = useState(ticks);

    if (heard.serverNow !== serverNow) {
        const at = ticks();
        setHeard({ serverNow, at });
        setNow(at);
    }

    useEffect(() => {
        const timer = window.setInterval(() => setNow(ticks()), 1000);

        return () => window.clearInterval(timer);
    }, []);

    return Date.parse(heard.serverNow) + Math.max(0, now - heard.at);
}

/** Whole seconds from one moment to another, never below 0. */
export const secondsBetween = (
    from: number | string,
    to: number | string,
): number => {
    const at = (moment: number | string) =>
        typeof moment === 'string' ? Date.parse(moment) : moment;

    return Math.max(0, Math.floor((at(to) - at(from)) / 1000));
};
