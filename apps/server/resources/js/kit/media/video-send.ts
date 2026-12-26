// One write of a video page (plan-WP-23, 23a), for doctors and staff. A second press while one is on its way does nothing. The
// page stays as it is (`preserveState`), so a film that is being sent goes on, and typed text stays also when somebody else
// changed the video meanwhile: the fields stand on `useVersionedForm`, everything else starts again in `onStale`.
//
// A write with an Idempotency-Key happens once, also when its answer got lost: the same content goes with the same key until the
// answer is known.
import type { HttpExceptionResponse, Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { problemOf, problemText } from '@/kit/auth/code-step';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { toast } from '@/kit/feedback/toast';
import { errorWords } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';

/** `withKey`: the route asks for an Idempotency-Key. `doneAt`: the page that shows the result when an earlier press did it. */
type Keyed =
    | { withKey: true; doneAt: string }
    | { withKey?: undefined; doneAt?: undefined };

export type VideoWrite = PendingAction &
    Keyed & {
        /** Which button it is, for its spinner. */
        name?: string;
        /** Said when the server took it; a function reads it from the page that came. */
        said?: string | ((page: Page) => string);
        /** Said when no answer came. */
        lost?: string;
    };

type Heard = {
    onDone?: (page: Page) => void;
    onRefused?: (errors: Record<string, string>) => void;
    /** The video was changed meanwhile, and the page has the fresh one now. */
    onStale?: () => void;
    /** After every answer, and after none. */
    onEnd?: () => void;
};

export function useVideoSend() {
    const { t } = useI18n();
    const isRunning = useRef(false);
    /** The key of a write whose answer nobody knows yet. */
    const open = useRef<{ content: string; key: string } | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const toNextPage = useNextPage();
    /** The button that was pressed. It is switched off while it waits, and a browser takes the focus from such a button. */
    const pressed = useRef<Element | null>(null);

    useEffect(() => {
        const button = pressed.current;

        if (busy !== null || button === null) {
            return;
        }
        pressed.current = null;

        // The page may have led somewhere better: to a wrong field, or to the heading of the new state.
        if (document.activeElement === document.body && button.isConnected) {
            (button as HTMLElement).focus({ preventScroll: true });
        }
    }, [busy]);

    const keyOf = ({ method, url, data }: PendingAction): string => {
        const content = JSON.stringify([method, url, data]);

        if (open.current?.content !== content) {
            open.current = { content, key: newKey() };
        }

        return open.current.key;
    };

    const send = (
        {
            withKey,
            doneAt,
            name = 'send',
            said,
            lost = t('videos_common.form.no_answer'),
            ...action
        }: VideoWrite,
        { onDone, onRefused, onStale, onEnd }: Heard = {},
    ) => {
        if (isRunning.current) {
            return;
        }

        let known: 'done' | 'other' | null = null;
        isRunning.current = true;
        pressed.current = document.activeElement;
        setBusy(name);
        setErrors({});

        const say = (page: Page) => {
            if (said !== undefined) {
                toast.success(typeof said === 'string' ? said : said(page));
            }
        };
        const refuse = (found: Record<string, string>) => {
            if (found.stale_write !== undefined) {
                onStale?.();

                return;
            }

            setErrors(found);
            onRefused?.(found);
        };
        /** Nobody knows whether it went through. The error page of the server would take the place of what was typed. */
        const failed = ({ status }: HttpExceptionResponse) => {
            if (status < 500) {
                return undefined;
            }
            refuse({ form: t('videos_common.form.server_failed') });

            return false;
        };
        const finish = () => {
            isRunning.current = false;
            setBusy(null);
            onEnd?.();
        };

        sendAction(
            action,
            toNextPage({
                preserveState: true,
                ...(withKey
                    ? { headers: { 'Idempotency-Key': keyOf(action) } }
                    : {}),
                onSuccess: (page) => {
                    open.current = null;
                    const problem = problemOf(page);

                    if (problem !== null) {
                        refuse({ form: problemText(t, problem) });

                        return;
                    }

                    say(page);
                    onDone?.(page);
                },
                onError: (found) => {
                    // The page was open too long, which the server says itself. An earlier press is as unknown as it was.
                    if ('expired' in found) {
                        return;
                    }

                    open.current = null;
                    refuse(errorWords(found));
                },
                onNetworkError: () => {
                    refuse({ form: lost });

                    return false;
                },
                onHttpException: (response) => {
                    switch (keyAnswer(response)) {
                        case 'done':
                            known = 'done';

                            return false;
                        case 'other':
                            known = 'other';
                            open.current = null;
                            refuse({ form: lost });

                            return false;
                        case 'running':
                            refuse({ form: lost });

                            return false;
                        case null:
                            return failed(response);
                    }
                },
                onFinish: () => {
                    if (known === 'done' && doneAt !== undefined) {
                        // Still busy: the kept answer is empty, only the page that opens now shows that it is done.
                        router.visit(
                            doneAt,
                            toNextPage({
                                onSuccess: (page) => {
                                    open.current = null;
                                    say(page);
                                },
                                onNetworkError: () => {
                                    refuse({ form: lost });

                                    return false;
                                },
                                onHttpException: failed,
                                onFinish: finish,
                            }),
                        );

                        return;
                    }

                    finish();

                    if (known === 'other') {
                        router.reload();
                    }
                },
            }),
        );
    };

    return { send, busy, errors, setErrors };
}

/**
 * What the server says about the key (App\Core\Http\Middleware\Idempotency). `done`: an earlier press did it. `other`: the key
 * stands for other content. `running`: the first press is still at work.
 */
function keyAnswer({
    headers,
    data,
}: Pick<HttpExceptionResponse, 'headers' | 'data'>):
    | 'done'
    | 'other'
    | 'running'
    | null {
    if (
        Object.keys(headers).some(
            (name) => name.toLowerCase() === 'idempotent-replayed',
        )
    ) {
        return 'done';
    }

    const { code } = (
        typeof data === 'object' && data !== null ? data : {}
    ) as { code?: unknown };

    return code === 'idempotency_key_reused'
        ? 'other'
        : code === 'idempotency_request_in_progress'
          ? 'running'
          : null;
}

/** A random UUID; `crypto.randomUUID` is missing on a page opened without https (a phone on the office network). */
export function newKey(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes]
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');

    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}
