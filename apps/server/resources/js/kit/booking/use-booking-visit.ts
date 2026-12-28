// One visit of the booking pages that must never end in silence: a used-up limit, a broken server and
// a dead line each come back as a word the page can act on, and none of them opens a dialog over 999.
// A visit can be stopped from the page ("none of these" is on its way and a sign is ticked meanwhile).
import { http } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { VisitOptions } from '@inertiajs/core';
import { isSignInPage } from '@/lib/forget-history';
import { keepMyself } from '@/lib/page-activity';
import { isBehindWrite } from '@/lib/who-asked';

/** `session`: the session has ended, and the sign-in page was not put over this one (`staysAtSignIn`). */
export type VisitFailure = 'limit' | 'server' | 'line' | 'session';

export function useBookingVisit() {
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<VisitFailure | null>(null);
    // The visit that counts: what an older one still says is not heard any more.
    const current = useRef(0);
    const stop = useRef<(() => void) | null>(null);

    /** The options of a visit of this page, with every way it can end. */
    const options = (
        own: VisitOptions = {},
        { staysAtSignIn = false }: { staysAtSignIn?: boolean } = {},
    ): VisitOptions => {
        const mine = ++current.current;
        const counts = () => mine === current.current;
        const failed = (how: VisitFailure): false => {
            if (counts()) {
                setFailure(how);
            }

            return false;
        };

        // Read before Inertia shows it: a visit that is stopped now changes nothing on the page. That the browser
        // forgets the earlier pages is done for every answer of the app (lib/forget-history.ts).
        const letGo = staysAtSignIn ? keepMyself() : null;
        const unwatch = staysAtSignIn
            ? http.onResponse((response) => {
                  if (counts() && isSignInPage(response)) {
                      failed('session');
                      stop.current?.();
                  }

                  return response;
              })
            : null;

        setBusy(true);
        setFailure(null);

        return {
            ...own,
            onCancelToken: (token) => {
                stop.current = () => token.cancel();
            },
            onHttpException: (response) =>
                failed(
                    response.status === 429 && !isBehindWrite(response)
                        ? 'limit'
                        : 'server',
                ),
            onNetworkError: () => failed('line'),
            onFinish: (visit) => {
                letGo?.();
                unwatch?.();
                if (counts()) {
                    stop.current = null;
                    setBusy(false);
                }
                own.onFinish?.(visit);
            },
        };
    };

    /** Stops the visit on its way; nothing it still answers is shown. */
    const cancel = () => {
        const end = stop.current;

        current.current += 1;
        stop.current = null;
        setBusy(false);
        end?.();
    };

    return { busy, failure, options, cancel, forget: () => setFailure(null) };
}
