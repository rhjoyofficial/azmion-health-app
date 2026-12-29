// One write of a support page. It goes with an Idempotency-Key: the same press keeps its key until the answer is known, so pressing
// again after a dead line sends nothing twice. The page stays as it is; the form empties itself in `onDone`.
import type { HttpExceptionResponse, Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { problemOf, problemText } from '@/kit/auth/code-step';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { errorWords } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { newKey } from '@/kit/media/video-send';
import { isBehindWrite } from '@/lib/who-asked';

export type KeyedWrite = {
    url: string;
    data: Record<string, string | boolean | null>;
    /** The page that shows what became of it when an earlier press did it. */
    doneAt: string;
    onDone: () => void;
};

export function useKeyedSend(): {
    send: (write: KeyedWrite) => void;
    busy: boolean;
    /** By field; `form` for the whole of it. */
    errors: Record<string, string>;
} {
    const { t } = useI18n();
    const isRunning = useRef(false);
    /** The key of a write whose answer nobody knows. */
    const open = useRef<{ content: string; key: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const keyOf = ({ url, data }: KeyedWrite): string => {
        const content = JSON.stringify([url, data]);

        if (open.current?.content !== content) {
            open.current = { content, key: newKey() };
        }

        return open.current.key;
    };

    const send = (write: KeyedWrite) => {
        if (isRunning.current) {
            return;
        }

        isRunning.current = true;
        setBusy(true);
        setErrors({});

        let isDoneBefore = false;
        const free = () => {
            isRunning.current = false;
            setBusy(false);
        };
        const lose = () => {
            // Two sentences: that nobody knows, and that pressing again is safe.
            setErrors({
                form: t('feedback.failed.change'),
                again: t('feedback.failed.repeat_hint'),
            });

            return false as const;
        };
        const take = (page: Page) => {
            open.current = null;
            const problem = problemOf(page);

            if (problem === null) {
                write.onDone();
            } else {
                setErrors({ form: problemText(t, problem) });
            }
        };

        sendAction(
            { method: 'post', url: write.url, data: write.data },
            {
                preserveState: true,
                preserveScroll: true,
                headers: { 'Idempotency-Key': keyOf(write) },
                onSuccess: take,
                onError: (found) => {
                    open.current = null;
                    setErrors(errorWords(found));
                },
                onNetworkError: lose,
                onHttpException: (response) => {
                    if (wasDoneBefore(response)) {
                        isDoneBefore = true;

                        return false;
                    }

                    // Every other refusal is said by the frame of the page, once.
                    return response.status >= 500 ||
                        isBehindWrite(response) ||
                        isStillRunning(response)
                        ? lose()
                        : undefined;
                },
                onFinish: () => {
                    if (!isDoneBefore) {
                        free();

                        return;
                    }

                    // The kept answer is empty: only the page itself shows what stands there now.
                    router.visit(write.doneAt, {
                        preserveState: true,
                        preserveScroll: true,
                        onSuccess: take,
                        onNetworkError: lose,
                        onHttpException: lose,
                        onFinish: free,
                    });
                },
            },
        );
    };

    return { send, busy, errors };
}

function wasDoneBefore({
    headers,
}: Pick<HttpExceptionResponse, 'headers'>): boolean {
    return Object.keys(headers).some(
        (name) => name.toLowerCase() === 'idempotent-replayed',
    );
}

function isStillRunning({
    data,
}: Pick<HttpExceptionResponse, 'data'>): boolean {
    const { code } = (
        typeof data === 'object' && data !== null ? data : {}
    ) as { code?: unknown };

    return code === 'idempotency_request_in_progress';
}
