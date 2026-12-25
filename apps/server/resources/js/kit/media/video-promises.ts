// The ticks of the promises about a film (plan-WP-23 decision 16), for doctors and staff. A tick is a word about ONE film, given
// under ONE wording: with another film or other words every box is empty again.
import { useEffect, useState } from 'react';

type Ticks = Record<string, boolean>;

const NONE: Ticks = {};

/** `about`: whatever tells one film and one wording from the next. */
export function usePromiseTicks(about: string) {
    const [ticks, setTicks] = useState({ about, given: NONE });

    // While rendering, not after it: no press can ever send the old ticks with the new film.
    if (ticks.about !== about) {
        setTicks({ about, given: NONE });
    }

    useEffect(() => {
        // Coming back with Back: the browser may have kept the whole page, with its ticks.
        const comeBack = (event: PageTransitionEvent) => {
            if (event.persisted) {
                setTicks((now) => ({ ...now, given: NONE }));
            }
        };

        window.addEventListener('pageshow', comeBack);

        return () => window.removeEventListener('pageshow', comeBack);
    }, []);

    return {
        given: ticks.about === about ? ticks.given : NONE,
        tick: (key: string, isTicked: boolean) =>
            setTicks((now) => ({
                ...now,
                given: { ...now.given, [key]: isTicked },
            })),
        clear: () => setTicks((now) => ({ ...now, given: NONE })),
    };
}
