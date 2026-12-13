// Server-driven list plumbing shared by DataTable and AuditTrail (plan-WP-06 decision 24, R6):
// every change is ONE router.get with the ListQuery names and `only: [prop]`; errors come back
// as an error state (never Inertia's modal); cursor lists append with "Load more".
import { router, usePage } from '@inertiajs/react';
import { useMemo, useState, useSyncExternalStore } from 'react';
import { nextListState, parseListState, toQuery } from './list-query';
import type { ListChange, ListState, Paginated } from './list-query';

type VisitCallbacks = {
    onStart: () => void;
    onFinish: () => void;
    onSuccess: () => void;
    onHttpException: (response: { status: number }) => false;
    onNetworkError: () => false;
};

/** URL state, busy and error flags, and the one way to change the list. */
export function useListVisit(
    prop: string,
    allowed: { filters: readonly string[]; sorts: readonly string[] },
    data: unknown,
) {
    const page = usePage();
    const state: ListState = useMemo(
        () => parseListState(page.url),
        [page.url],
    );
    const errors = (page.props as { errors?: Record<string, unknown> }).errors;
    const listError =
        typeof errors?.list === 'string' ? errors.list : undefined;
    const [busy, setBusy] = useState(false);
    // The data a failure happened on: new data means a later visit worked, so the error is stale.
    const [failedOn, setFailedOn] = useState<{
        data: unknown;
        status?: number;
    } | null>(null);

    const callbacks: VisitCallbacks = {
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onSuccess: () => setFailedOn(null),
        onHttpException: (response) => {
            // 403 = no permission: the list shows the in-place block, not "try again" (R15).
            setFailedOn({ data, status: response.status });

            return false;
        },
        onNetworkError: () => {
            setFailedOn({ data });

            return false;
        },
    };

    const visit = (change: ListChange) => {
        router.get(state.path, toQuery(nextListState(state, change), allowed), {
            only: [prop],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...callbacks,
        });
    };

    const retry = () => router.reload({ only: [prop], ...callbacks });

    return {
        state,
        busy,
        failed: failedOn !== null && failedOn.data === data,
        forbidden:
            failedOn !== null &&
            failedOn.data === data &&
            failedOn.status === 403,
        listError,
        visit,
        retry,
    };
}

/**
 * Rows of a cursor list: "Load more" appends the next page; any other new envelope (a sort or
 * filter change, a reload) replaces the rows. The URL keeps the first page (`preserveUrl`).
 */
export function useCursorList<T>(
    prop: string,
    data: Paginated<T> | undefined,
    allowed: { filters: readonly string[]; sorts: readonly string[] },
) {
    const page = usePage();
    const [view, setView] = useState({ source: data, rows: data?.data ?? [] });
    const [appending, setAppending] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [moreFailed, setMoreFailed] = useState(false);

    if (view.source !== data) {
        setView({
            source: data,
            rows:
                appending && data
                    ? [...view.rows, ...data.data]
                    : (data?.data ?? []),
        });
        setAppending(false);
        setMoreFailed(false);
    }

    const meta = data?.meta;
    const nextCursor =
        meta && 'next_cursor' in meta && meta.has_more
            ? meta.next_cursor
            : null;

    const stop = () => {
        setAppending(false);
        setMoreFailed(true);

        return false as const;
    };

    const loadMore = () => {
        if (nextCursor === null) {
            return;
        }

        const state = parseListState(page.url);
        setAppending(true);
        setMoreFailed(false);
        router.get(
            state.path,
            { ...toQuery(state, allowed), cursor: nextCursor },
            {
                only: [prop],
                preserveState: true,
                preserveScroll: true,
                preserveUrl: true,
                onStart: () => setLoadingMore(true),
                onFinish: () => setLoadingMore(false),
                onCancel: () => setAppending(false),
                onHttpException: stop,
                onNetworkError: stop,
            },
        );
    };

    return {
        rows: view.rows,
        hasMore: nextCursor !== null,
        loadMore,
        loadingMore,
        moreFailed,
    };
}

const NARROW = '(max-width: 767px)';

function subscribeNarrow(callback: () => void): () => void {
    if (typeof window.matchMedia !== 'function') {
        return () => undefined;
    }

    const query = window.matchMedia(NARROW);
    query.addEventListener('change', callback);

    return () => query.removeEventListener('change', callback);
}

/** Below 768 px (spec/06): tables become stacked cards. No matchMedia (tests, old browsers) = wide. */
export function useNarrow(): boolean {
    return useSyncExternalStore(
        subscribeNarrow,
        () =>
            typeof window.matchMedia === 'function' &&
            window.matchMedia(NARROW).matches,
        () => false,
    );
}
