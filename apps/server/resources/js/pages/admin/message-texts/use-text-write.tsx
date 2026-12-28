// One write of a message text (plan-WP-15 decision 19): save, publish, go back. The page stays as it is whatever comes, because all
// that is typed on it lives in `useVersionedForm`. Each write has an Idempotency-Key: the same press goes with the same key until its
// answer is known, so pressing again after a dead line does it once. Publishing may ask for the second step first.
import type { HttpExceptionResponse, Page } from '@inertiajs/core';
import { router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { problemOf, problemText } from '@/kit/auth/code-step';
import {
    StepUpDialog,
    needsStepUp,
    sendAction,
} from '@/kit/auth/step-up-dialog';
import { toast } from '@/kit/feedback/toast';
import { errorWords } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminStepUp } from '@/kit/layouts/admin-page';
import { newKey } from '@/kit/media/video-send';
import { isBehindWrite } from '@/lib/who-asked';

export type TextWrite = {
    /** Which button it is, for its spinner. */
    name: string;
    url: string;
    data: Record<string, string | number | null>;
    /** The server has taken it, with the page as it is now. */
    onDone: (page: Page) => void;
    /** Field errors and `form`; not for a page that is no longer the latest, which the form says itself. */
    onRefused: (errors: Record<string, string>) => void;
    /** Whatever came: the window that asked can close. */
    onEnd?: () => void;
};

export function useTextWrite(): {
    send: (write: TextWrite) => void;
    /** The button whose write is on its way. */
    busy: string | null;
    /** The window of the second step; render it once. */
    dialog: ReactNode;
} {
    const { t } = useI18n();
    const { url } = usePage();
    const stepUp = useAdminStepUp();
    const isRunning = useRef(false);
    /** The key of a write whose answer nobody knows. */
    const open = useRef<{ content: string; key: string } | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [waiting, setWaiting] = useState<TextWrite | null>(null);

    const keyOf = ({ url: to, data }: TextWrite): string => {
        const content = JSON.stringify([to, data]);

        if (open.current?.content !== content) {
            open.current = { content, key: newKey() };
        }

        return open.current.key;
    };

    const send = (write: TextWrite) => {
        if (isRunning.current) {
            return;
        }

        isRunning.current = true;
        setBusy(write.name);

        let isDoneBefore = false;
        const free = () => {
            isRunning.current = false;
            setBusy(null);
        };
        const refuse = (errors: Record<string, string>) => {
            write.onEnd?.();

            if (errors.stale_write === undefined) {
                write.onRefused(errors);
            }
        };
        const lose = () => {
            refuse({ form: t('message_texts.lost') });

            return false as const;
        };
        const take = (page: Page) => {
            open.current = null;
            const problem = problemOf(page);

            if (problem !== null) {
                refuse({ form: problemText(t, problem) });

                return;
            }

            write.onEnd?.();
            write.onDone(page);
        };

        sendAction(
            { method: 'post', url: write.url, data: write.data },
            {
                preserveState: true,
                headers: { 'Idempotency-Key': keyOf(write) },
                onSuccess: (page) => {
                    if (needsStepUp(page) && stepUp !== null) {
                        write.onEnd?.();
                        setWaiting(write);

                        return;
                    }

                    take(page);
                },
                onError: (errors) => {
                    open.current = null;
                    refuse(errorWords(errors));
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
                        : write.onEnd?.();
                },
                onFinish: () => {
                    if (!isDoneBefore) {
                        free();

                        return;
                    }

                    // An earlier press did it, and its kept answer is empty: only the page itself shows what stands there now.
                    router.visit(url, {
                        preserveState: true,
                        preserveScroll: true,
                        onSuccess: (page) => {
                            toast.success(t('message_texts.done_before'));
                            take(page);
                        },
                        onNetworkError: lose,
                        onHttpException: lose,
                        onFinish: free,
                    });
                },
            },
        );
    };

    const dialog =
        stepUp === null ? null : (
            <StepUpDialog
                open={waiting !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setWaiting(null);
                    }
                }}
                method={stepUp.method}
                stepUpUrl={stepUp.url}
                stepUpMinutes={stepUp.minutes}
                onConfirmed={() => {
                    setWaiting(null);

                    if (waiting !== null) {
                        send(waiting);
                    }
                }}
            />
        );

    return { send, busy, dialog };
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
