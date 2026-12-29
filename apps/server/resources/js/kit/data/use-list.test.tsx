// The list hooks, called the way the lists of WP-06 to WP-12 call them (no option: nothing may
// change for them) and with the search word of plan-WP-18 decision 21, which travels only in the
// header X-Dorodi-Search. The real router is in use-list-search.test.tsx.
import { router } from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/setup';
import type { Paginated } from './list-query';
import { useCursorList, useListVisit } from './use-list';

const mockedRouter = vi.mocked(router);
// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const get = mockedRouter.get;
// oxlint-disable-next-line typescript/unbound-method
const reload = mockedRouter.reload;
// oxlint-disable-next-line typescript/unbound-method
const on = mockedRouter.on;

const ALLOWED = { filters: ['kind'], sorts: ['title'] };
const WORD = 'রক্ত sugar';
const ENCODED = encodeURIComponent(WORD);

type Paper = { id: string };

function papers(ids: string[], next: string | null = null): Paginated<Paper> {
    return {
        data: ids.map((id) => ({ id })),
        meta: { limit: 20, has_more: next !== null, next_cursor: next },
        links: { next: null },
    };
}

type Options = Record<string, unknown> & {
    headers?: Record<string, string>;
    onSuccess?: (page: unknown) => void;
    onNetworkError?: (error: Error) => unknown;
};

/** What the last router.get asked for. */
function asked(): { url: unknown; query: unknown; options: Options } {
    const [url, query, options] = get.mock.calls.at(-1) ?? [];

    return { url, query, options: options as unknown as Options };
}

/** The keys of a visit's options, so a new one cannot slip in unseen. */
const keys = (options: Options) => Object.keys(options).sort();

const LIST_KEYS = [
    'onFinish',
    'onHttpException',
    'onNetworkError',
    'onStart',
    'onSuccess',
    'only',
    'preserveScroll',
    'preserveState',
    'replace',
];

const MORE_KEYS = [
    'onCancel',
    'onFinish',
    'onHttpException',
    'onNetworkError',
    'onStart',
    'only',
    'preserveScroll',
    'preserveState',
    'preserveUrl',
];

/** A searching list: both hooks together, as a page uses them. */
function searching(data = papers(['p1'], 'c2')) {
    return renderHook(() => {
        const list = useListVisit('papers', ALLOWED, data, { search: true });
        const more = useCursorList('papers', data, ALLOWED, {
            search: list.shownWord,
        });

        return { list, more };
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/papers?filter%5Bkind%5D=report&sort=title&page=3');
});

describe('a list without the search option stays as it was', () => {
    it('one change is one visit, with the same options as before and no header', () => {
        const data = papers(['p1']);
        const { result } = renderHook(() =>
            useListVisit('papers', ALLOWED, data),
        );
        act(() => result.current.visit({ sort: '-title' }));

        expect(get).toHaveBeenCalledTimes(1);
        const { url, query, options } = asked();
        expect(url).toBe('/papers');
        expect(query).toEqual({ filter: { kind: 'report' }, sort: '-title' });
        expect(keys(options)).toEqual(LIST_KEYS);
        expect(options).toMatchObject({
            only: ['papers'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    });

    it('retry is one reload of its own prop, without a header', () => {
        const data = papers(['p1']);
        const { result } = renderHook(() =>
            useListVisit('papers', ALLOWED, data),
        );
        act(() => result.current.retry());

        expect(get).not.toHaveBeenCalled();
        expect(reload).toHaveBeenCalledTimes(1);
        const options = reload.mock.calls[0]?.[0] as unknown as Options;
        expect(options.only).toEqual(['papers']);
        expect(keys(options)).toEqual(
            LIST_KEYS.filter(
                (key) => !/^(preserveScroll|preserveState|replace)$/.test(key),
            ),
        );
    });

    it('"Load more" sends the cursor, keeps the address and sends no header', () => {
        const data = papers(['p1'], 'c2');
        const { result } = renderHook(() =>
            useCursorList('papers', data, ALLOWED),
        );
        act(() => result.current.loadMore());

        const { url, query, options } = asked();
        expect(url).toBe('/papers');
        expect(query).toEqual({
            filter: { kind: 'report' },
            sort: 'title',
            page: 3,
            cursor: 'c2',
        });
        expect(keys(options)).toEqual(MORE_KEYS);
        expect(options).toMatchObject({
            only: ['papers'],
            preserveState: true,
            preserveScroll: true,
            preserveUrl: true,
        });
    });

    it('listens to nothing, so Back asks for nothing', () => {
        const data = papers(['p1']);
        renderHook(() => useListVisit('papers', ALLOWED, data));

        expect(on).not.toHaveBeenCalled();
        expect(get).not.toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();
    });
});

describe('the search word', () => {
    it('goes in the header, percent-encoded, and never in the address', () => {
        const { result } = searching();
        act(() => result.current.list.search(`  ${WORD} `));

        const { url, query, options } = asked();
        expect(options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });
        expect(url).toBe('/papers');
        // A new word starts on the first page; the filter and the order stay.
        expect(query).toEqual({ filter: { kind: 'report' }, sort: 'title' });
        expect(keys(options)).toEqual([...LIST_KEYS, 'headers'].sort());
        expect(result.current.list.word).toBe(WORD);
    });

    it('stays on for a filter, an order and a retry', () => {
        const { result } = searching();
        act(() => result.current.list.search(WORD));
        act(() => result.current.list.visit({ filters: { kind: null } }));
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });

        act(() => result.current.list.visit({ sort: '-title' }));
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });

        const before = get.mock.calls.length;
        act(() => result.current.list.retry());
        expect(get).toHaveBeenCalledTimes(before + 1);
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });
    });

    it('an emptied field sends no header at all, and neither does what follows', () => {
        const { result } = searching();
        act(() => result.current.list.search(WORD));
        act(() => asked().options.onSuccess?.({}));

        for (const empty of ['', '   ']) {
            act(() => result.current.list.search(empty));
            expect(asked().options).not.toHaveProperty('headers');
            expect(result.current.list.word).toBe('');
        }

        act(() => asked().options.onSuccess?.({}));
        act(() => result.current.more.loadMore());
        expect(asked().query).toMatchObject({ cursor: 'c2' });
        expect(asked().options).not.toHaveProperty('headers');
        act(() => result.current.list.retry());
        expect(asked().options).not.toHaveProperty('headers');
    });

    it('"Load more" sends the word of the rows on the screen, also after a new word failed', () => {
        const { result } = searching();
        act(() => result.current.list.search(WORD));
        act(() => asked().options.onSuccess?.({}));
        act(() => result.current.more.loadMore());
        expect(asked().query).toMatchObject({ cursor: 'c2' });
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });
        expect(keys(asked().options)).toEqual([...MORE_KEYS, 'headers'].sort());

        // The cursor belongs to the rows of the first word; the retry asks for the new one.
        act(() => result.current.list.search('kidney'));
        act(() => {
            asked().options.onNetworkError?.(new Error('offline'));
        });
        expect(result.current.list.failed).toBe(true);
        act(() => result.current.more.loadMore());
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });
        act(() => result.current.list.retry());
        expect(asked().options.headers).toEqual({
            'X-Dorodi-Search': 'kidney',
        });
    });

    it("gives the server's words about it as searchError", () => {
        setPageProps(
            { errors: { search: 'Type 2 to 60 characters.' } },
            '/papers',
        );
        const { result } = searching();

        expect(result.current.list.searchError).toBe(
            'Type 2 to 60 characters.',
        );
    });
});

// The address changes only when the answer is there: a second choice before that was made from the old one, and the first was lost.
describe('a second change before the answer to the first', () => {
    const TWO = { filters: ['kind', 'state'], sorts: ['title'] };
    const twoFilters = () => {
        const data = papers(['p1']);

        return renderHook(() => useListVisit('papers', TWO, data)).result;
    };

    it('asks for both', () => {
        const result = twoFilters();
        act(() => result.current.visit({ filters: { kind: 'bill' } }));
        const first = asked().options as { onFinish?: () => void };
        act(() => result.current.visit({ filters: { state: 'new' } }));
        expect(asked().query).toEqual({
            filter: { kind: 'bill', state: 'new' },
            sort: 'title',
        });

        // The client ends the first visit when the second begins; that says nothing about the second.
        act(() => first.onFinish?.());
        act(() => result.current.visit({ sort: '-title' }));
        expect(asked().query).toEqual({
            filter: { kind: 'bill', state: 'new' },
            sort: '-title',
        });
    });

    it('goes on from the address again when the visit is over', () => {
        const result = twoFilters();
        act(() => result.current.visit({ filters: { kind: 'bill' } }));
        act(() => (asked().options as { onFinish?: () => void }).onFinish?.());
        act(() => result.current.visit({ filters: { state: 'new' } }));

        expect(asked().query).toEqual({
            filter: { kind: 'report', state: 'new' },
            sort: 'title',
        });
    });

    it('a search keeps a filter that was chosen just before it', () => {
        const data = papers(['p1']);
        const { result } = renderHook(() =>
            useListVisit('papers', TWO, data, { search: true }),
        );
        act(() => result.current.visit({ filters: { kind: 'bill' } }));
        act(() => result.current.search(WORD));

        expect(asked().query).toMatchObject({ filter: { kind: 'bill' } });
        expect(asked().options.headers).toEqual({ 'X-Dorodi-Search': ENCODED });
    });
});
