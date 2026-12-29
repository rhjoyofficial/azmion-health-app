// Server-driven list plumbing shared by DataTable and AuditTrail (plan-WP-06 decision 24, R6):
// every change is ONE router.get with the ListQuery names and `only: [prop]`; errors come back
// as an error state (never Inertia's modal); cursor lists append with "Load more".
// A list with a search word (`search: true`) sends it as a header, never in the URL (list-search.ts).
import { router, usePage } from '@inertiajs/react';
import {
    useEffect,
    useEffectEvent,
    useMemo,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
import { nextListState, parseListState, toQuery } from './list-query';
import type { ListChange, ListState, Paginated } from './list-query';
import {
    cameBackToDocument,
    cleanWord,
    rememberedWord,
    rememberWord,
    searchHeaders,
    viewerOf,
} from './list-search';

type VisitCallbacks = {
    onStart: () => void;
    onFinish: () => void;
    onSuccess: () => void;
    onHttpException: (response: { status: number }) => false;
    onNetworkError: () => false;
};

/**
 * URL state, busy and error flags, and the one way to change the list.
 *
 * `search: true` is for a list with a private search word. Then `search(word)` asks for it, `word`
 * is the word last asked for (the box shows it, also after Back), and every visit, retry and Back
 * sends it again. Give `shownWord`, the word of the rows on the screen, to useCursorList. A list
 * without the option sends no header and asks nothing on Back.
 */
export function useListVisit(
    prop: string,
    allowed: { filters: readonly string[]; sorts: readonly string[] },
    data: unknown,
    options: { search?: true } = {},
) {
    const page = usePage();
    const state: ListState = useMemo(
        () => parseListState(page.url),
        [page.url],
    );
    const errors = (page.props as { errors?: Record<string, unknown> }).errors;
    const listError =
        typeof errors?.list === 'string' ? errors.list : undefined;
    const searchError =
        typeof errors?.search === 'string' ? errors.search : undefined;
    const [busy, setBusy] = useState(false);
    // The data a failure happened on: new data means a later visit worked, so the error is stale.
    const [failedOn, setFailedOn] = useState<{
        data: unknown;
        status?: number;
    } | null>(null);
    const searching = options.search === true;
    const memory = `${prop} ${state.path}`;
    const viewer = viewerOf(page.props);
    const [word, setWord] = useState('');
    const [shownWord, setShownWord] = useState('');
    // What this list was left with: used only when Back brought the person here.
    const [leftWith] = useState(() =>
        searching ? rememberedWord(viewer, memory) : '',
    );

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

    // The address changes when the answer is there. A change before that goes on from what was asked last, or the first would be lost.
    const asking = useRef<{ from: ListState; next: ListState } | null>(null);
    const current = () =>
        asking.current?.from === state ? asking.current.next : state;

    const ask = (next: ListState, asked: string) => {
        const mine = { from: state, next };
        asking.current = mine;
        router.get(state.path, toQuery(next, allowed), {
            only: [prop],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...callbacks,
            onFinish: () => {
                // Not when a later visit has ended this one.
                if (asking.current === mine) {
                    asking.current = null;
                }

                callbacks.onFinish();
            },
            onSuccess: () => {
                callbacks.onSuccess();
                setShownWord(asked);
            },
            ...searchHeaders(asked),
        });
    };

    const visit = (change: ListChange) =>
        ask(nextListState(current(), change), word);

    /** `change` goes with the word in the same request: "Clear" empties the word and the filters. */
    const search = (typed: string, change: ListChange = {}) => {
        const next = cleanWord(typed);
        setWord(next);
        rememberWord(viewer, memory, next);
        // As for a filter: a new word starts on the first page.
        ask(nextListState(current(), { filters: {}, ...change }), next);
    };

    // A searching list asks with `ask`, not with a reload: a reload runs beside a later visit, and
    // its late answer would put the rows of the old word under the new one.
    const retry = () =>
        searching
            ? ask(state, word)
            : router.reload({ only: [prop], ...callbacks });

    // The history keeps the rows but not the word, so the rows are asked again with it.
    const back = useEffectEvent(() => {
        setWord(leftWith);
        setShownWord(leftWith);
        rememberWord(viewer, memory, leftWith);
        ask(state, leftWith);
    });
    const opened = useEffectEvent(() => {
        rememberWord(viewer, memory, '');

        if (cameBackToDocument()) {
            ask(state, '');
        }
    });

    useEffect(() => {
        if (!searching) {
            return;
        }

        opened();

        // Inertia puts the page in place first and then says how the person got here.
        return router.on('navigate', (event) => {
            if (event.detail.type === 'history') {
                back();
            }
        });
    }, [searching]);

    return {
        state,
        busy,
        failed: failedOn !== null && failedOn.data === data,
        forbidden:
            failedOn !== null &&
            failedOn.data === data &&
            failedOn.status === 403,
        listError,
        /** The server's words about the search word; they never repeat it. */
        searchError,
        word,
        shownWord,
        visit,
        search,
        retry,
    };
}

/**
 * Rows of a cursor list: "Load more" appends the next page; any other new envelope (a sort or
 * filter change, a reload) replaces the rows. The URL keeps the first page (`preserveUrl`).
 * `search` is the word that found these rows (`shownWord` of useListVisit), sent with the cursor.
 */
export function useCursorList<T>(
    prop: string,
    data: Paginated<T> | undefined,
    allowed: { filters: readonly string[]; sorts: readonly string[] },
    options: { search?: string } = {},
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
                ...searchHeaders(options.search),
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
