// One write of a video page (plan-WP-23, 23a), for doctors and staff. A second press while one is on its way does nothing. The
// page stays as it is (`preserveState`), so a film that is being sent goes on, and typed text stays also when somebody else
// changed the video meanwhile: the fields stand on `useVersionedForm`, everything else starts again in `onStale`.
import type { Page } from '@inertiajs/core';
import { useRef, useState } from 'react';
import { problemOf, problemText } from '@/kit/auth/code-step';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { toast } from '@/kit/feedback/toast';
import { errorWords } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';

export type VideoWrite = PendingAction & {
    /** The route asks for an Idempotency-Key. Every press gets a new one: a kept answer is empty, and the page would stand still. */
    withKey?: boolean;
    /** Which button it is, for its spinner. */
    name?: string;
    /** Said when the server took it. */
    said?: string;
    /** Said when no answer came. */
    lost?: string;
};

type Heard = {
    onDone?: (page: Page) => void;
    onRefused?: (errors: Record<string, string>) => void;
    /** The video was changed meanwhile, and the page has the fresh one now. */
    onStale?: () => void;
};

export function useVideoSend() {
    const { t } = useI18n();
    const isRunning = useRef(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const send = (
        {
            withKey = false,
            name = 'send',
            said,
            lost = t('videos_common.form.no_answer'),
            ...action
        }: VideoWrite,
        { onDone, onRefused, onStale }: Heard = {},
    ) => {
        if (isRunning.current) {
            return;
        }

        isRunning.current = true;
        setBusy(name);
        setErrors({});

        const refuse = (found: Record<string, string>) => {
            if (found.stale_write !== undefined) {
                onStale?.();

                return;
            }

            setErrors(found);
            onRefused?.(found);
        };

        sendAction(action, {
            preserveState: true,
            ...(withKey ? { headers: { 'Idempotency-Key': newKey() } } : {}),
            onSuccess: (page) => {
                const problem = problemOf(page);

                if (problem !== null) {
                    refuse({ form: problemText(t, problem) });

                    return;
                }

                if (said !== undefined) {
                    toast.success(said);
                }

                onDone?.(page);
            },
            onError: (found) => refuse(errorWords(found)),
            onNetworkError: () => {
                refuse({ form: lost });

                return false;
            },
            onFinish: () => {
                isRunning.current = false;
                setBusy(null);
            },
        });
    };

    return { send, busy, errors, setErrors };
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
