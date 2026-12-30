// A write of the doctor that happens once (plan-WP-17 decision 25): the same press goes out with the same Idempotency-Key until an
// answer comes. Without an answer the page asks the server what stands there, and says neither "done" nor "not done" before it knows.
import { useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { JsonFailure } from '@/kit/admin/request-json';
import { newKey } from '@/kit/media/video-send';

export type OnceResult<T> =
    | { is: 'done'; data: T }
    | { is: 'refused'; failure: JsonFailure }
    /** The line is dead or the server failed. The same press may go out again. */
    | { is: 'unknown' };

export function useOnce() {
    const [busy, setBusy] = useState(false);
    const isRunning = useRef(false);
    const press = useRef<{ what: string; key: string } | null>(null);

    const run = async <T>(
        url: string,
        body: Record<string, unknown>,
        method: 'POST' | 'PATCH' = 'POST',
    ): Promise<OnceResult<T> | null> => {
        // A double tap.
        if (isRunning.current) {
            return null;
        }

        const what = JSON.stringify([url, body]);

        if (press.current?.what !== what) {
            press.current = { what, key: newKey() };
        }

        isRunning.current = true;
        setBusy(true);
        const answer = await requestJson<T>(url, {
            method,
            body,
            headers: { 'Idempotency-Key': press.current.key },
        });
        isRunning.current = false;
        setBusy(false);

        if (answer.ok) {
            press.current = null;

            return { is: 'done', data: answer.data };
        }

        // Also while the first press still runs at the server.
        if (
            answer.status === 0 ||
            answer.status >= 500 ||
            answer.code === 'idempotency_request_in_progress'
        ) {
            return { is: 'unknown' };
        }

        press.current = null;

        return { is: 'refused', failure: answer };
    };

    return { run, busy };
}
