// One write of a part of a booking page. Nothing a person typed or said is ever lost by it: the page keeps its state whatever
// comes back, and a line that died or a server that failed is said in words beside the button. The errors stay with the
// part that sent: two parts of one page may both be refused under `form`.
//
// The held time may be over on the server before the page knows it. Then the answer is the page of a booking that ran out, and what
// is typed or said here and is nowhere else would be gone with this one: it waits for the question of the LeaveGuard.
import type {
    Errors,
    HttpResponse,
    Method,
    Page,
    RequestPayload,
} from '@inertiajs/core';
import { http, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { isExpired } from '@/kit/data/stale-write';
import { SIGN_IN_PAGES } from '@/lib/forget-history';
import { keepPage } from '@/lib/keeps-page';
import { useNextPage } from '@/lib/next-page';
import { useLeaveGuard } from './leave-guard';
import type { Unsaved } from './leave-guard';

export type SendOptions = {
    /** What is safe once this has arrived. */
    saves?: keyof Unsaved;
    /** Only these parts of the page are asked for (a GET). */
    only?: string[];
    /** The person has decided to leave (pay, let the time go): whatever page comes is shown. */
    leaves?: boolean;
    /** The server sends the browser to a page outside of ours, at the bank. This page goes at once, so nothing may hold it. */
    onAway?: () => void;
    /** Another visit of the page took its place: nobody knows an answer, and none will come. */
    onInterrupted?: () => void;
    /**
     * `isElsewhere`: the answer is another page. True = another write of the same press follows at once: when that page waits for a
     * question, the next answer brings it.
     */
    onDone?: (page: Page, isElsewhere: boolean) => boolean | void;
    /** `refused`: the server read it and said no. `turned_away`: it was not read (too many at once, the page is too old). */
    onRefused?: (why: Lost | 'refused' | 'turned_away') => boolean | void;
};

/** No answer came, or the server failed. `server` also when only the page behind the write was refused, by a limit for example. */
export type Lost = 'line' | 'server';

export type Send = {
    busy: boolean;
    /** Nobody knows whether it was saved. Every write of these pages may be sent twice. */
    lost: Lost | null;
    errors: Record<string, string>;
    clear: () => void;
    send: (
        method: Method,
        url: string,
        data: RequestPayload,
        options?: SendOptions,
    ) => void;
};

/** What `Inertia::location()` answers. Inertia itself then changes the address of the browser. */
const isSentAway = ({ status, headers }: HttpResponse) =>
    status === 409 && Boolean(headers['x-inertia-location']);

const pathOf = (url: string) => new URL(url, window.location.origin).pathname;

/** The page of Inertia in an answer, as the server wrote it. */
function pageIn({ data }: HttpResponse): Page | null {
    try {
        const page = JSON.parse(String(data)) as Partial<Page>;

        return page.component === undefined ? null : (page as Page);
    } catch {
        return null;
    }
}

const isRefusal = ({ props }: Page) =>
    Object.keys(props.errors ?? {}).length > 0;

export function useSend(): Send {
    const nextPage = useNextPage();
    const { component } = usePage();
    const { unsavedNow, askToLeave } = useLeaveGuard();
    const [busy, setBusy] = useState(false);
    const [lost, setLost] = useState<Lost | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // The state comes a render later than a second press.
    const underWay = useRef(false);

    const clear = () => {
        setLost(null);
        setErrors({});
    };

    return {
        busy,
        lost,
        errors,
        clear,
        send: (
            method,
            url,
            data,
            {
                saves,
                only,
                leaves = false,
                onDone,
                onRefused,
                onInterrupted,
                onAway,
            } = {},
        ) => {
            if (underWay.current) {
                return;
            }

            underWay.current = true;
            setBusy(true);
            clear();

            let stop = () => {};
            let isAnswered = false;
            const done = () => {
                underWay.current = false;
                setBusy(false);
            };
            const failed = (how: Lost) => {
                isAnswered = true;
                setLost(how);
                onRefused?.(how);
            };
            const succeeded = (page: Page) => {
                isAnswered = true;
                // Before the next write of the same press.
                done();

                return onDone?.(page, page.component !== component) === true;
            };
            const refused = (found: Errors) => {
                isAnswered = true;

                // Not read at all, and the notice of the server says it. The error has no words.
                if (isExpired(found)) {
                    return onRefused?.('turned_away') === true;
                }

                setErrors(
                    Object.fromEntries(
                        Object.entries(found).map(([field, words]) => [
                            field,
                            String(words),
                        ]),
                    ),
                );

                return onRefused?.('refused') === true;
            };
            /** The page of this answer, when it would take away something that is nowhere else. */
            const takingAway = (response: HttpResponse): Page | null => {
                const { words, recording } = unsavedNow();
                const page =
                    !leaves && (words || recording) ? pageIn(response) : null;

                // The end of a session is never held up.
                if (
                    page === null ||
                    page.component === component ||
                    SIGN_IN_PAGES.includes(page.component)
                ) {
                    return null;
                }

                const isSafe = (what: keyof Unsaved) =>
                    saves === what && !isRefusal(page);

                return (words && !isSafe('words')) ||
                    (recording && !isSafe('recording'))
                    ? page
                    : null;
            };
            // Read before Inertia shows it: a visit that is stopped now changes nothing on the page. The server has done its part.
            const unwatchAnswers = http.onResponse((response) => {
                const page = takingAway(response);

                if (page !== null) {
                    isAnswered = true;
                    stop();

                    const goesOn = isRefusal(page)
                        ? refused(page.props.errors as Errors)
                        : succeeded(page);

                    if (!goesOn) {
                        askToLeave(() =>
                            router.visit(window.location.pathname, nextPage()),
                        );
                    }
                }

                return response;
            });

            // The client gives a 409 to nobody who listens for answers: it is an error there (lib/forget-history.ts). The browser leaves
            // after this, and the visit ends while this page still stands: that is no lost answer.
            const unwatchErrors = http.onError((error) => {
                if (
                    'response' in error &&
                    isSentAway(error.response) &&
                    pathOf(error.url ?? '') === pathOf(url)
                ) {
                    isAnswered = true;
                    onAway?.();
                }
            });

            router.visit(
                url,
                nextPage(
                    keepPage(
                        {
                            method,
                            data,
                            ...(only === undefined ? {} : { only }),
                            preserveState: true,
                            onCancelToken: (token) => {
                                stop = () => token.cancel();
                            },
                            onSuccess: (page) => {
                                succeeded(page);
                            },
                            onError: (found) => {
                                refused(found);
                            },
                            // The write itself. The page behind it is `failed('server')` below (lib/keeps-page.ts).
                            onHttpException: () => {
                                isAnswered = true;
                                onRefused?.('turned_away');
                            },
                            onNetworkError: () => {
                                failed('line');

                                return false;
                            },
                            onFinish: () => {
                                unwatchAnswers();
                                unwatchErrors();
                                done();

                                if (!isAnswered) {
                                    onInterrupted?.();
                                }
                            },
                        },
                        () => failed('server'),
                    ),
                ),
            );
        },
    };
}

/** What a page of a booking holds of one part after a visit: beside the booking (steps), or in `own` (show). */
export function partOf<T>(page: Page, name: 'intake' | 'voice'): T | null {
    const props = page.props as Record<string, unknown> & {
        own?: Record<string, unknown>;
    };

    return ((props[name] ?? props.own?.[name]) as T | undefined) ?? null;
}
