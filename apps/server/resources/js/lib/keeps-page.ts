// For a page that knows more than "we do not know whether it was saved" and says itself, beside the button, that the server failed.
// Every page keeps what was typed when a write fails, also without this (hooks/use-failed-answer-toast.ts).
import type { VisitOptions } from '@inertiajs/core';
import { isBehindWrite } from './who-asked';

/**
 * `onServerFailed`: nobody knows whether it was saved. Our server failed, or the web server in front of it, or the write went through
 * and the page behind it was refused. Every other refusal goes its usual way.
 */
export function keepPage(
    options: VisitOptions,
    onServerFailed: () => void,
): VisitOptions {
    return {
        ...options,
        onHttpException: (response) => {
            if (response.status >= 500 || isBehindWrite(response)) {
                onServerFailed();

                return false;
            }

            return options.onHttpException?.(response);
        },
    };
}
