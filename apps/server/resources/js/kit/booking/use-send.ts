// One write of a part of a booking page. Nothing a person typed or said is ever lost by it: the page keeps its state whatever
// comes back, and a line that died or a server that failed is said in words beside the button. The errors stay with the
// part that sent: two parts of one page may both be refused under `form`.
import type { Errors, Method, Page, RequestPayload } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { keepPage } from '@/lib/keeps-page';
import { useNextPage } from '@/lib/next-page';

export type SendOptions = {
    onDone?: (page: Page) => void;
    onRefused?: () => void;
};

/** No answer came, or the server failed. */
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

export function useSend(): Send {
    const nextPage = useNextPage();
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
        send: (method, url, data, { onDone, onRefused } = {}) => {
            if (underWay.current) {
                return;
            }

            underWay.current = true;
            setBusy(true);
            clear();

            const done = () => {
                underWay.current = false;
                setBusy(false);
            };

            router.visit(
                url,
                nextPage(
                    keepPage(
                        {
                            method,
                            data,
                            preserveState: true,
                            onSuccess: (page: Page) => {
                                // Before the next write of the same press.
                                done();
                                onDone?.(page);
                            },
                            onError: (found: Errors) => {
                                setErrors(
                                    Object.fromEntries(
                                        Object.entries(found).map(
                                            ([field, words]) => [
                                                field,
                                                String(words),
                                            ],
                                        ),
                                    ),
                                );
                                onRefused?.();
                            },
                            onHttpException: () => {
                                onRefused?.();
                            },
                            onNetworkError: () => {
                                setLost('line');
                                onRefused?.();

                                return false;
                            },
                            onFinish: done,
                        },
                        () => {
                            setLost('server');
                            onRefused?.();
                        },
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
