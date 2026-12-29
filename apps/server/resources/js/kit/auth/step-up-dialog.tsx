// Step-up (plan-WP-07 decision 25, R6): a sensitive action (turn two-step off, change the phone,
// new recovery codes, an authenticator, settings marked for it) needs a fresh second step. The
// page sends the action as usual; when the server answers with the problem `step_up_required`,
// this dialog asks for the PIN (or the authenticator code for a TOTP user, never the PIN), POSTs it
// to the step-up URL from the props, and on success sends the ORIGINAL action again. The intent
// lives only in memory: no URL carries it.
import type {
    Errors,
    Page,
    RequestPayload,
    VisitOptions,
} from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { useCallback, useState } from 'react';
import { keepUnlessStale, unlessExpired } from '@/kit/data/stale-write';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { keepPage } from '@/lib/keeps-page';
import { useNextPage } from '@/lib/next-page';
import type { AuthProblem, SecondStepMethod } from '@/types/auth-pages';
import {
    PIN_LENGTH,
    SecondStepField,
    firstError,
    keepInDialog,
    problemOf,
    problemText,
} from './code-step';

export type ActionMethod = 'post' | 'put' | 'patch' | 'delete';

/** One request of a security page: where, how and what (never a secret in the URL). */
export type PendingAction = {
    method: ActionMethod;
    url: string;
    data?: Record<string, unknown>;
};

export type RunOptions = {
    /** The server took the action (the next page came back without a step-up request). */
    onSuccess?: (page: Page) => void;
    /** Field errors came back. */
    onError?: (errors: Errors) => void;
    /** The action waits for the step-up dialog (the caller may close its own dialog). */
    onDeferred?: () => void;
    onFinish?: () => void;
    /**
     * Only for a page whose fields all live in `useVersionedForm`: keep them after a stale save
     * too (`true`), so that long typing is not lost. The form is `outdated` then and holds the
     * save back. Every other page starts again from its fresh props (the default).
     */
    preserveState?: VisitOptions['preserveState'];
    /** Only for a page that says itself that the server failed: it stays then, with what was typed (lib/keeps-page.ts). */
    onServerFailed?: () => void;
    /** Only for a page that says itself that no answer came: without it the message for the whole page says it. */
    onLineDead?: () => void;
};

/** Adds the place of the answer to a send. Left out = lib/next-page.ts: this page keeps its place, another one opens at its top. */
export type PlaceOfAnswer = (options: VisitOptions) => VisitOptions;

/** Sends an action now (or again after a step-up). */
export type RunAction = (action: PendingAction, options?: RunOptions) => void;

/** Sends one action with Inertia: POST through `router.post`, PUT and DELETE through `visit`. */
export function sendAction(action: PendingAction, options: VisitOptions = {}) {
    const visit: VisitOptions = {
        preserveScroll: true,
        // A stale save comes back as the fresh page: start again from its props (kit/data/stale-write.ts).
        preserveState: keepUnlessStale,
        ...options,
        // Nothing was refused when the page was only open too long: the caller hears just the end of it.
        onError: unlessExpired(options.onError),
    };
    const data = (action.data ?? {}) as RequestPayload;

    if (action.method === 'post') {
        router.post(action.url, data, visit);

        return;
    }

    router.visit(action.url, { ...visit, method: action.method, data });
}

/** What the caller wants to keep: its own `preserveState` (an `undefined` would switch the default off), the page when the server fails. */
export function keepingState({
    preserveState,
    onServerFailed,
    onLineDead,
}: RunOptions): VisitOptions {
    const own: VisitOptions =
        preserveState === undefined ? {} : { preserveState };

    if (onLineDead !== undefined) {
        own.onNetworkError = () => {
            onLineDead();

            return false;
        };
    }

    return onServerFailed === undefined ? own : keepPage(own, onServerFailed);
}

/** True when the page that came back asks for a fresh second step. */
export function needsStepUp(page: Page): boolean {
    return problemOf(page)?.code === 'step_up_required';
}

/** The step-up dialog: one field (PIN or authenticator code), Cancel and Confirm. */
export function StepUpDialog({
    open,
    onOpenChange,
    method,
    stepUpUrl,
    stepUpMinutes,
    onConfirmed,
    place,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    method: SecondStepMethod;
    stepUpUrl: string;
    stepUpMinutes: number;
    /** Called after the server accepted the second step. */
    onConfirmed: () => void;
    place?: PlaceOfAnswer;
}) {
    const { t } = useI18n();
    const [value, setValue] = useState('');
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);
    const [wasOpen, setWasOpen] = useState(open);
    const field = method === 'pin' ? 'pin' : 'code';
    const nextPage = useNextPage();

    // A closed dialog forgets what was typed (adjusting state on a prop change, during render).
    if (open !== wasOpen) {
        setWasOpen(open);

        if (!open) {
            setValue('');
            setError(undefined);
        }
    }

    const confirm = (typed: string = value) => {
        if (busy) {
            return;
        }

        if (typed.length !== PIN_LENGTH) {
            setError(
                method === 'pin'
                    ? t('auth_errors.pin_format')
                    : t('auth.code_format'),
            );

            return;
        }

        // No answer, so the action was not sent either: the dialog stays and says so. A used-up limit
        // (429) goes on to the toast of the app.
        const noAnswer = () => {
            setValue('');
            setError(t('auth.problem.generic'));

            return false as const;
        };

        setError(undefined);
        const visit: VisitOptions = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onBeforeUpdate: keepInDialog,
            onSuccess: (page: Page) => {
                const problem: AuthProblem | null = problemOf(page);

                if (problem) {
                    setValue('');
                    setError(problemText(t, problem));

                    return;
                }

                onConfirmed();
            },
            onNetworkError: noAnswer,
            onHttpException: ({ status }) =>
                status >= 500 ? noAnswer() : undefined,
            onError: (errors: Errors) => {
                setValue('');
                setError(
                    firstError(errors, [field, 'pin', 'code']) ??
                        t('auth.problem.generic'),
                );
            },
        };
        router.post(
            stepUpUrl,
            { [field]: typed } as RequestPayload,
            (place ?? nextPage)(visit),
        );
    };

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={ShieldCheck}
            title={t('auth.confirm_it_is_you')}
            description={
                method === 'pin'
                    ? t('auth.step_up.pin_body')
                    : t('auth.step_up.totp_body')
            }
            confirmLabel={t('auth.confirm')}
            onConfirm={() => confirm()}
            busy={busy}
        >
            <SecondStepField
                id="step-up-field"
                method={method}
                value={value}
                onChange={(next) => {
                    setValue(next);
                    setError(undefined);
                }}
                onComplete={(next) => confirm(next)}
                error={error}
                hint={t('auth.step_up.hint', { m: stepUpMinutes })}
            />
        </ConfirmDialog>
    );
}

/**
 * `run(action)` sends an action; when the server asks for a step-up, the dialog opens and, once
 * the second step is accepted, the same action (same data, same callbacks) is sent again.
 * `confirmFirst(goOn)` is for a call that is no visit (requestJson) and was answered with
 * `step_up_required`: the same dialog, and `goOn` once the second step is accepted.
 * Render `dialog` once in the page.
 */
export function useStepUp({
    stepUpUrl,
    method,
    stepUpMinutes,
    place,
}: {
    stepUpUrl: string;
    method: SecondStepMethod;
    stepUpMinutes: number;
    place?: PlaceOfAnswer;
}) {
    const [pending, setPending] = useState<
        | { action: PendingAction; options: RunOptions }
        | { goOn: () => void }
        | null
    >(null);
    const nextPage = useNextPage();
    const placed = place ?? nextPage;

    const run: RunAction = useCallback(
        (action, options = {}) => {
            const visit: VisitOptions = {
                onSuccess: (page: Page) => {
                    if (needsStepUp(page)) {
                        setPending({ action, options });
                        options.onDeferred?.();

                        return;
                    }

                    options.onSuccess?.(page);
                },
                onError: (errors: Errors) => options.onError?.(errors),
                onFinish: () => options.onFinish?.(),
                ...keepingState(options),
            };
            sendAction(action, placed(visit));
        },
        [placed],
    );

    const confirmFirst = useCallback(
        (goOn: () => void) => setPending({ goOn }),
        [],
    );

    const dialog = (
        <StepUpDialog
            open={pending !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setPending(null);
                }
            }}
            method={method}
            stepUpUrl={stepUpUrl}
            stepUpMinutes={stepUpMinutes}
            place={place}
            onConfirmed={() => {
                const waiting = pending;
                setPending(null);

                if (waiting === null) {
                    return;
                }

                if ('goOn' in waiting) {
                    waiting.goOn();
                } else {
                    run(waiting.action, waiting.options);
                }
            }}
        />
    );

    return { run, confirmFirst, dialog, open: pending !== null };
}
