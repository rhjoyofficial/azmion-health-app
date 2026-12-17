// The list state lives in the URL, with the parameter names of App\Core\Http\ListQuery
// (plan-WP-06 decision 24, R6): sort=-created_at, filter[name]=value, page, limit, cursor.
// The browser never sorts, filters or pages rows itself: it only builds the next query.

/** Page mode (admin tables): page numbers and a total. */
export type PageMeta = {
    page: number;
    limit: number;
    total: number;
    last_page: number;
};

/** Cursor mode (big lists): "Load more". */
export type CursorMeta = {
    limit: number;
    has_more: boolean;
    next_cursor: string | null;
};

/** The envelope ListQuery returns, exactly: {data, meta, links}. */
export type Paginated<T> = {
    data: T[];
    meta: PageMeta | CursorMeta;
    links: Record<string, string | null>;
};

/** The server's ceiling (core.pagination.max_size); the kit never asks for more, never for "all". */
export const MAX_LIMIT = 100;

/** Page sizes offered: 10 (low data), 20 (default), 50, 100 (Figma C7 51:851). */
export const PAGE_SIZES = [10, 20, 50, 100] as const;

export function isPageMeta(meta: PageMeta | CursorMeta): meta is PageMeta {
    return 'page' in meta;
}

export type ListState = {
    path: string;
    /** "column" or "-column"; undefined = the server's default order. */
    sort?: string;
    filters: Record<string, string>;
    page?: number;
    limit?: number;
    /** Every other query parameter of the page, kept as it is (never `cursor`). */
    rest: Record<string, string>;
};

export type ListQueryPayload = Record<
    string,
    string | number | Record<string, string>
>;

const FILTER_KEY = /^filter\[([^\]]+)\]$/;

function positiveInt(value: string | null): number | undefined {
    if (value === null || !/^[1-9][0-9]{0,8}$/.test(value)) {
        return undefined;
    }

    return Number(value);
}

/** Reads the list state from the page URL (`usePage().url`, path plus query). */
export function parseListState(url: string): ListState {
    const [path, search = ''] = url.split('?', 2);
    const params = new URLSearchParams(search.split('#')[0]);
    const state: ListState = { path, filters: {}, rest: {} };

    params.forEach((value, key) => {
        const filter = FILTER_KEY.exec(key);

        if (filter) {
            state.filters[filter[1]] = value;
        } else if (key === 'sort') {
            state.sort = value;
        } else if (key === 'page') {
            state.page = positiveInt(value);
        } else if (key === 'limit') {
            state.limit = positiveInt(value);
        } else if (key !== 'cursor') {
            state.rest[key] = value;
        }
    });

    return state;
}

export type ListChange = {
    sort?: string | null;
    filters?: Record<string, string | null | undefined>;
    page?: number;
    limit?: number;
};

/**
 * The next list state. A sort, filter or size change goes back to page 1 (R6b); an empty
 * filter is dropped, never sent as `filter[q]=` (R6a); the size never goes above MAX_LIMIT.
 */
export function nextListState(state: ListState, change: ListChange): ListState {
    const next: ListState = {
        ...state,
        filters: { ...state.filters },
        rest: { ...state.rest },
    };
    let resetPage = false;

    if (change.sort !== undefined) {
        next.sort = change.sort ?? undefined;
        resetPage = true;
    }

    if (change.filters) {
        for (const [name, value] of Object.entries(change.filters)) {
            if (value === null || value === undefined || value.trim() === '') {
                delete next.filters[name];
            } else {
                next.filters[name] = value.trim();
            }
        }
        resetPage = true;
    }

    if (change.limit !== undefined) {
        next.limit = Math.min(Math.max(1, Math.trunc(change.limit)), MAX_LIMIT);
        resetPage = true;
    }

    if (change.page !== undefined) {
        next.page = Math.max(1, Math.trunc(change.page));
    }

    if (resetPage) {
        next.page = undefined;
    }

    return next;
}

/**
 * The query object for `router.get`. Only filters the list declares and sorts it offers are
 * sent (R6a: anything else would be a 422); page 1 is the default, so it is left out.
 */
export function toQuery(
    state: ListState,
    allowed: { filters: readonly string[]; sorts: readonly string[] },
): ListQueryPayload {
    const query: ListQueryPayload = { ...state.rest };
    const filters = Object.fromEntries(
        Object.entries(state.filters).filter(
            ([name, value]) => allowed.filters.includes(name) && value !== '',
        ),
    );

    if (Object.keys(filters).length > 0) {
        query.filter = filters;
    }

    if (state.sort && allowed.sorts.includes(state.sort.replace(/^-/, ''))) {
        query.sort = state.sort;
    }

    if (state.page !== undefined && state.page > 1) {
        query.page = state.page;
    }

    if (state.limit !== undefined) {
        query.limit = Math.min(state.limit, MAX_LIMIT);
    }

    return query;
}
