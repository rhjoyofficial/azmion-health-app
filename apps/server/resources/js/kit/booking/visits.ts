// The visits a part asked of the (mocked) Inertia router, and the server's answers to them, for tests only.
import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act } from '@testing-library/react';
import { vi } from 'vite-plus/test';

// oxlint-disable-next-line typescript/unbound-method
export const visit = vi.mocked(router.visit);

export function lastVisit(): [string, VisitOptions] {
    const [url, options] = visit.mock.lastCall ?? [''];

    // Every part here sends to an address the server gave it, which is a text.
    return [url as string, options ?? {}];
}

/** `component`: the page that comes. The one of the tests is called "test" (kit/test/setup.ts). */
export function serverAnswers(
    props: Record<string, unknown> = {},
    component = 'test',
): void {
    const [, options] = lastVisit();

    act(() => {
        options.onSuccess?.({ component, props } as never);
        options.onFinish?.({} as never);
    });
}

/** Another visit of the page took the place of this one: Inertia ends it without an answer. */
export function visitEnds(): void {
    const [, options] = lastVisit();

    act(() => {
        options.onFinish?.({} as never);
    });
}

export function serverRefuses(errors: Record<string, string>): void {
    const [, options] = lastVisit();

    act(() => {
        options.onError?.(errors);
        options.onFinish?.({} as never);
    });
}

export function lineDies(): void {
    const [, options] = lastVisit();

    act(() => {
        options.onNetworkError?.(new Error('offline'));
        options.onFinish?.({} as never);
    });
}

/** The server fails and the page stays (lib/keeps-page.ts). True when the page took the failure on itself. */
export function serverFails(status = 500): boolean {
    const [, options] = lastVisit();
    let isTaken = false;

    act(() => {
        isTaken = options.onHttpException?.({ status } as never) === false;
        options.onFinish?.({} as never);
    });

    return isTaken;
}
