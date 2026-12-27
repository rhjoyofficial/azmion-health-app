// One write of a video page (plan-WP-23, 23a), for doctors and staff. A second press of the same button while it waits or is on its way
// does nothing; the press of another form waits for its turn (write-line.tsx). The page stays as it is (`preserveState`), so a film that is being sent goes on, and typed text stays also when somebody else
// changed the video meanwhile: the fields stand on `useVersionedForm`, everything else starts again in `onStale`.
//
// A write with an Idempotency-Key happens once, also when its answer got lost: the same content goes with the same key until the
// answer is known.
import type { HttpExceptionResponse, Page } from '@inertiajs/core';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { problemOf, problemText } from '@/kit/auth/code-step';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { useLeaveGuard } from '@/kit/booking/leave-guard';
import { toast } from '@/kit/feedback/toast';
import { errorWords } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import { isBehindWrite, noteHeard } from '@/lib/who-asked';
import { useLine, useSayLeft } from './write-line';
import type { End } from './write-line';

/** `withKey`: the route asks for an Idempotency-Key. `doneAt`: the page that shows the result when an earlier press did it. */
type Keyed =
    | { withKey: true; doneAt: string }
    | { withKey?: undefined; doneAt?: undefined };

/** `held`: the form holds it back and says why. `gone`: what was pressed is not there any more. */
type NoData = 'held' | 'gone';

export type VideoWrite = Omit<PendingAction, 'data'> &
    Keyed & {
        /** A function is asked when the turn of this write has come: the version, and what was typed, are those of that moment. */
        data?: PendingAction['data'] | (() => PendingAction['data'] | NoData);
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
    /** After every answer, and after none. Not when it was never sent. */
    onEnd?: () => void;
};

export function useVideoSend() {
    const { t } = useI18n();
    const line = useLine();
    const { leaveNow } = useLeaveGuard();
    const { url } = usePage();
    /** It waits for its turn, or it is on its way. */
    const isRunning = useRef(false);
    const isGone = useRef(false);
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

    useEffect(() => {
        isGone.current = false;

        return () => {
            isGone.current = true;
        };
    }, []);

    const keyOf = ({ method, url, data }: PendingAction): string => {
        const content = JSON.stringify([method, url, data]);

        if (open.current?.content !== content) {
            open.current = { content, key: newKey() };
        }

        return open.current.key;
    };

    const free = () => {
        isRunning.current = false;
        setBusy(null);
    };
    /** For when there is no form any more that could say it. */
    const sayLeft = useSayLeft();

    const send = (write: VideoWrite, heard: Heard = {}) => {
        if (isRunning.current) {
            return;
        }

        isRunning.current = true;
        pressed.current = document.activeElement;
        setBusy(write.name ?? 'send');
        setErrors({});
        line.add({
            isPress: true,
            isKnown: () => open.current !== null,
            start: (end) => {
                const { data } = write;
                const now = isGone.current
                    ? 'gone'
                    : typeof data === 'function'
                      ? data()
                      : data;

                if (now === 'gone' || now === 'held') {
                    free();

                    if (now === 'gone') {
                        sayLeft('gone');
                    }
                    end(false);

                    return;
                }

                sendNow({ ...write, data: now }, heard, end);
            },
            drop: (why) => {
                free();

                if (why === 'gone' || why === 'left' || isGone.current) {
                    sayLeft(why === 'left' ? 'left' : 'gone');

                    return;
                }

                setErrors({
                    form: {
                        before: t('videos_common.form.not_sent_after'),
                        lost: t('videos_common.form.no_answer'),
                        server: t('videos_common.form.server_failed'),
                    }[why],
                });
            },
        });
    };

    const sendNow = (
        {
            withKey,
            doneAt,
            name: _name,
            said,
            lost = t('videos_common.form.no_answer'),
            ...action
        }: Omit<VideoWrite, 'data'> & Pick<PendingAction, 'data'>,
        { onDone, onRefused, onStale, onEnd }: Heard,
        end: End,
    ) => {
        let known: 'done' | 'other' | null = null;
        let isDone = false;
        let isCut = false;
        let visit: object | null = null;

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
        const loseIt = () => {
            line.beUnsure(url);
            refuse({ form: lost });
        };
        /**
         * Nobody knows whether it went through: the server failed, or only the page behind the write did, whatever its status is.
         * Any other refusal is said by the app, once (hooks/server-words.ts).
         */
        const failed = (response: HttpExceptionResponse) => {
            if (response.status < 500 && !isBehindWrite(response)) {
                return undefined;
            }
            line.beUnsure(url);
            refuse({ form: t('videos_common.form.server_failed') });

            return false;
        };
        /** Another visit ended this one. Not lost yet: the answer may have led to that visit itself, and then it ends once more. */
        const onCancel = () => {
            isCut = true;

            // What became of it is said here, or on the next page (write-line.tsx): the frame of the page has no words for it.
            if (visit !== null) {
                noteHeard(visit);
            }
        };
        const finish = () => {
            if (isCut) {
                isCut = false;
                line.beUnsure(url);
                end.cut();

                return;
            }

            free();
            onEnd?.();
            end(isDone);
        };

        sendAction(
            action,
            toNextPage({
                preserveState: true,
                ...(withKey
                    ? { headers: { 'Idempotency-Key': keyOf(action) } }
                    : {}),
                onStart: (started) => {
                    visit = started;
                },
                onCancel,
                onSuccess: (page) => {
                    open.current = null;
                    line.beSure();
                    const problem = problemOf(page);

                    if (problem !== null) {
                        refuse({ form: problemText(t, problem) });

                        return;
                    }

                    isDone = true;
                    say(page);
                    onDone?.(page);
                },
                // Not called when the page was open too long, which the server says itself: an earlier press is as unknown as it was.
                onError: (found) => {
                    open.current = null;
                    line.beSure();
                    refuse(errorWords(found));
                },
                onNetworkError: () => {
                    loseIt();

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
                            // The page is loaded again at once, below.
                            refuse({ form: lost });

                            return false;
                        case 'running':
                            loseIt();

                            return false;
                        case null:
                            return failed(response);
                    }
                },
                onFinish: () => {
                    if (known === 'done' && doneAt !== undefined) {
                        // Still busy: the kept answer is empty, only the page that opens now shows that it is done.
                        // Its own way on, not somebody leaving.
                        leaveNow(() =>
                            router.visit(
                                doneAt,
                                toNextPage({
                                    onSuccess: (page) => {
                                        open.current = null;
                                        isDone = true;
                                        line.beSure();
                                        say(page);
                                    },
                                    onNetworkError: () => {
                                        loseIt();

                                        return false;
                                    },
                                    onHttpException: failed,
                                    onCancel,
                                    onFinish: finish,
                                }),
                            ),
                        );

                        return;
                    }

                    finish();

                    if (known === 'other') {
                        line.refresh();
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
