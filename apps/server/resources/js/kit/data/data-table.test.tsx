import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { DataTable } from './data-table';
import type { Column, FilterDef } from './data-table';
import {
    MAX_LIMIT,
    nextListState,
    parseListState,
    toQuery,
} from './list-query';
import type { Paginated } from './list-query';

type Row = { id: string; name: string; status: string; fee: number };

const rows: Row[] = [
    { id: 'r1', name: 'Farid Ahmed', status: 'open', fee: 300 },
    { id: 'r2', name: 'Rahima Begum', status: 'closed', fee: 1250 },
];

const columns: Column<Row>[] = [
    {
        key: 'name',
        header: 'Patient',
        cell: (row) => row.name,
        sortKey: 'name',
        priority: 1,
    },
    { key: 'status', header: 'Status', cell: (row) => row.status, priority: 2 },
    {
        key: 'fee',
        header: 'Amount',
        cell: (row) => `${row.fee}`,
        sortKey: 'fee',
        align: 'end',
    },
];

const filters: FilterDef[] = [
    { kind: 'search', name: 'q', label: 'Search by name' },
    {
        kind: 'select',
        name: 'status',
        label: 'Status',
        options: [
            { value: 'open', label: 'Open' },
            { value: 'closed', label: 'Closed' },
        ],
    },
    {
        kind: 'chips',
        name: 'when',
        label: 'When',
        options: [
            { value: 'today', label: 'Today' },
            { value: 'week', label: 'This week' },
        ],
    },
];

function pageEnvelope(
    data: Row[] = rows,
    meta: Partial<{
        page: number;
        limit: number;
        total: number;
        last_page: number;
    }> = {},
): Paginated<Row> {
    return {
        data,
        meta: { page: 1, limit: 20, total: 248, last_page: 13, ...meta },
        links: {},
    };
}

function cursorEnvelope(data: Row[], next: string | null): Paginated<Row> {
    return {
        data,
        meta: { limit: 2, has_more: next !== null, next_cursor: next },
        links: { next: next === null ? null : `/admin/items?cursor=${next}` },
    };
}

function Table({
    data,
    withFilters = true,
    selectable = false,
}: {
    data: Paginated<Row> | undefined;
    withFilters?: boolean;
    selectable?: boolean;
}) {
    const [selected, setSelected] = useState<string[]>([]);

    return (
        <DataTable
            prop="items"
            data={data}
            columns={columns}
            caption="Consults"
            getRowId={(row) => row.id}
            rowLabel={(row) => row.name}
            filters={withFilters ? filters : undefined}
            selection={
                selectable
                    ? {
                          selected,
                          onChange: setSelected,
                          actions: <button type="button">Suspend</button>,
                      }
                    : undefined
            }
            exportHref="/admin/items/export"
        />
    );
}

const mockedRouter = vi.mocked(router);
// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const get = mockedRouter.get;
// oxlint-disable-next-line typescript/unbound-method
const reload = mockedRouter.reload;

/** The options object of the last router.get call. */
function lastOptions(): Record<string, (...args: unknown[]) => unknown> {
    const call = get.mock.calls.at(-1);

    return (call?.[2] ?? {}) as Record<string, (...args: unknown[]) => unknown>;
}

function stubWidth(narrow: boolean) {
    vi.stubGlobal(
        'matchMedia',
        (query: string) =>
            ({
                matches: narrow && query.includes('max-width'),
                media: query,
                addEventListener: () => undefined,
                removeEventListener: () => undefined,
            }) as unknown as MediaQueryList,
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/admin/items');
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('DataTable: markup', () => {
    it('is a real table with a caption, column headers and aria-sort', async () => {
        setPageProps({}, '/admin/items?sort=-fee');
        const { container } = renderKit(<Table data={pageEnvelope()} />);
        const table = screen.getByRole('table', { name: 'Consults' });

        expect(within(table).getAllByRole('columnheader')).toHaveLength(3);
        expect(
            screen.getByRole('columnheader', { name: /Patient/ }),
        ).toHaveAttribute('aria-sort', 'none');
        expect(
            screen.getByRole('columnheader', { name: /Amount/ }),
        ).toHaveAttribute('aria-sort', 'descending');
        expect(
            screen.getByRole('columnheader', { name: 'Status' }),
        ).not.toHaveAttribute('aria-sort');
        expect(within(table).getAllByRole('row')).toHaveLength(3);
        expect(
            screen.getByRole('cell', { name: 'Farid Ahmed' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Export/ })).toHaveAttribute(
            'href',
            '/admin/items/export',
        );
        await expectNoAxeViolations(container);
    });

    it('escapes cell values (text, never markup)', () => {
        const hostile = [{ ...rows[0], name: '<img src=x onerror=alert(1)>' }];
        const { container } = renderKit(<Table data={pageEnvelope(hostile)} />);

        expect(container.querySelector('img')).toBeNull();
        expect(
            screen.getByRole('cell', { name: '<img src=x onerror=alert(1)>' }),
        ).toBeInTheDocument();
    });
});

describe('DataTable: every change is one router.get with the ListQuery names', () => {
    it('a sort click cycles ascending, descending, server default, with only: [prop]', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Table data={pageEnvelope()} />);

        await user.click(screen.getByRole('button', { name: 'Patient' }));
        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name' },
            expect.objectContaining({
                only: ['items'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            }),
        );

        setPageProps({}, '/admin/items?sort=name');
        rerender(<Table data={pageEnvelope()} />);
        await user.click(screen.getByRole('button', { name: 'Patient' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: '-name' },
            expect.anything(),
        );

        setPageProps({}, '/admin/items?sort=-name');
        rerender(<Table data={pageEnvelope()} />);
        await user.click(screen.getByRole('button', { name: 'Patient' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
        expect(get).toHaveBeenCalledTimes(3);
    });

    it('a sort or filter change goes back to page 1, keeps other parameters, drops the cursor and unknown sorts', async () => {
        const user = userEvent.setup();
        setPageProps(
            {},
            '/admin/items?tab=all&page=3&filter[status]=open&cursor=abc&sort=secret',
        );
        renderKit(<Table data={pageEnvelope(rows, { page: 3 })} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Status' }),
            'closed',
        );

        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { tab: 'all', filter: { status: 'closed' } },
            expect.objectContaining({ only: ['items'] }),
        );
    });

    it('a filter chip sets and clears its filter', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Table data={pageEnvelope()} />);

        await user.click(screen.getByRole('button', { name: 'Today' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { filter: { when: 'today' } },
            expect.anything(),
        );

        setPageProps({}, '/admin/items?filter[when]=today');
        rerender(<Table data={pageEnvelope()} />);
        expect(screen.getByRole('button', { name: 'Today' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await user.click(screen.getByRole('button', { name: 'Today' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
    });

    it('the search waits 300 ms after the last key, and a cleared search sends no filter', () => {
        vi.useFakeTimers();
        setPageProps({}, '/admin/items?filter[q]=fa');
        renderKit(<Table data={pageEnvelope()} />);
        const search = screen.getByRole('searchbox', {
            name: 'Search by name',
        });

        fireEvent.change(search, { target: { value: 'far' } });
        act(() => {
            vi.advanceTimersByTime(200);
        });
        fireEvent.change(search, { target: { value: 'fari' } });
        act(() => {
            vi.advanceTimersByTime(299);
        });
        expect(get).not.toHaveBeenCalled();
        act(() => {
            vi.advanceTimersByTime(1);
        });
        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { filter: { q: 'fari' } },
            expect.anything(),
        );

        fireEvent.change(search, { target: { value: '   ' } });
        act(() => {
            vi.advanceTimersByTime(300);
        });
        expect(get).toHaveBeenCalledTimes(2);
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
    });

    it('clear removes every filter at once', async () => {
        const user = userEvent.setup();
        setPageProps(
            {},
            '/admin/items?filter[q]=fa&filter[status]=open&sort=name',
        );
        renderKit(<Table data={pageEnvelope()} />);

        await user.click(screen.getByRole('button', { name: 'Clear' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name' },
            expect.anything(),
        );
    });

    it('a page change sends page, and the summary and current page are shown', async () => {
        const user = userEvent.setup();
        setPageProps({}, '/admin/items?page=2&sort=name');
        renderKit(<Table data={pageEnvelope(rows, { page: 2 })} />);

        expect(screen.getByText('Showing 21 to 40 of 248')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Page 2' })).toHaveAttribute(
            'aria-current',
            'page',
        );

        await user.click(screen.getByRole('button', { name: 'Page 3' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name', page: 3 },
            expect.anything(),
        );
        await user.click(screen.getByRole('button', { name: 'Previous page' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name' },
            expect.anything(),
        );
        await user.click(screen.getByRole('button', { name: 'Next page' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name', page: 3 },
            expect.anything(),
        );
        expect(get).toHaveBeenCalledTimes(3);
    });

    it('a page size change sends limit and goes back to page 1; no size above 100 and no "all"', async () => {
        const user = userEvent.setup();
        setPageProps({}, '/admin/items?page=4');
        renderKit(<Table data={pageEnvelope(rows, { page: 4 })} />);
        const size = screen.getByRole('combobox', { name: 'Rows per page' });
        const values = within(size)
            .getAllByRole('option')
            .map((option) => (option as HTMLOptionElement).value);

        expect(
            values
                .map(Number)
                .every((v) => Number.isInteger(v) && v >= 1 && v <= MAX_LIMIT),
        ).toBe(true);
        expect(values).not.toContain('all');

        await user.selectOptions(size, '50');
        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { limit: 50 },
            expect.anything(),
        );
    });

    it('never asks the server for more than 100 rows, whatever the URL says', () => {
        const state = parseListState(
            '/admin/items?limit=5000&filter[q]=&filter[x]=1',
        );

        expect(toQuery(state, { filters: ['q'], sorts: [] })).toEqual({
            limit: MAX_LIMIT,
        });
        expect(
            toQuery(nextListState(state, { limit: 1000 }), {
                filters: [],
                sorts: [],
            }),
        ).toEqual({ limit: 100 });
    });
});

describe('DataTable: states', () => {
    it('loading while the prop is not there yet (deferred)', () => {
        renderKit(<Table data={undefined} />);

        expect(screen.getByRole('status')).toHaveAttribute('aria-busy', 'true');
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('empty without filters, "no match" with a clear action when filters are on', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <Table data={pageEnvelope([], { total: 0, last_page: 1 })} />,
        );

        expect(screen.getByText('Nothing here yet')).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();

        setPageProps({}, '/admin/items?filter[status]=open');
        rerender(<Table data={pageEnvelope([], { total: 0, last_page: 1 })} />);
        expect(screen.getByText('No results match')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Clear filters' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
    });

    it('keeps the old rows with aria-busy and a progress line while a request runs', () => {
        renderKit(<Table data={pageEnvelope()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Patient' }));

        act(() => {
            lastOptions().onStart?.();
        });
        expect(screen.getByRole('table')).toHaveAttribute('aria-busy', 'true');
        expect(screen.getByText('Farid Ahmed')).toBeInTheDocument();
        expect(screen.getByText('Updating the list')).toBeInTheDocument();

        act(() => {
            lastOptions().onFinish?.();
        });
        expect(screen.getByRole('table')).toHaveAttribute('aria-busy', 'false');
    });

    it('an HTTP error shows the error block (no Inertia modal) and Retry reloads only the prop', async () => {
        const user = userEvent.setup();
        renderKit(<Table data={pageEnvelope()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Patient' }));

        let result: unknown;
        act(() => {
            result = lastOptions().onHttpException?.({ status: 500 });
        });
        expect(result).toBe(false);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Something went wrong',
        );

        await user.click(screen.getByRole('button', { name: 'Try again' }));
        expect(reload).toHaveBeenCalledTimes(1);
        expect(reload).toHaveBeenLastCalledWith(
            expect.objectContaining({ only: ['items'] }),
        );
    });

    it('a 403 shows the "no permission" block in place (R15)', () => {
        renderKit(<Table data={pageEnvelope()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Patient' }));

        act(() => {
            lastOptions().onHttpException?.({ status: 403 });
        });
        expect(
            screen.getByText('You do not have permission'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Try again' }),
        ).not.toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('a network error shows the error block too', () => {
        renderKit(<Table data={pageEnvelope()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Patient' }));

        let result: unknown;
        act(() => {
            result = lastOptions().onNetworkError?.(new Error('offline'));
        });
        expect(result).toBe(false);
        expect(screen.getByRole('alert')).toBeInTheDocument();
    });

    it('a bad list query (errors.list from the server) shows its message and a way back', async () => {
        const user = userEvent.setup();
        setPageProps(
            {
                errors: {
                    list: 'This list cannot be searched or sorted that way.',
                },
            },
            '/admin/items?filter[q]=x&sort=fee',
        );
        renderKit(<Table data={pageEnvelope()} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This list cannot be searched or sorted that way.',
        );
        await user.click(screen.getByRole('button', { name: 'Clear filters' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
    });
});

describe('DataTable: cursor lists', () => {
    it('"Load more" appends the next page and a sort change starts again', async () => {
        const user = userEvent.setup();
        const first = cursorEnvelope(rows, 'c1');
        const { rerender } = renderKit(
            <Table data={first} withFilters={false} />,
        );

        expect(
            screen.queryByRole('navigation', { name: 'Pagination' }),
        ).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Load more' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { cursor: 'c1' },
            expect.objectContaining({
                only: ['items'],
                preserveUrl: true,
                preserveState: true,
            }),
        );

        const second = cursorEnvelope(
            [{ id: 'r3', name: 'Karim Mia', status: 'open', fee: 50 }],
            null,
        );
        rerender(<Table data={second} withFilters={false} />);
        expect(screen.getAllByRole('row')).toHaveLength(4);
        expect(
            screen.queryByRole('button', { name: 'Load more' }),
        ).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Patient' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name' },
            expect.anything(),
        );
        rerender(
            <Table
                data={cursorEnvelope([rows[1]], 'c9')}
                withFilters={false}
            />,
        );
        expect(screen.getAllByRole('row')).toHaveLength(2);
    });

    it('a failed "Load more" does not make the next list append', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <Table data={cursorEnvelope(rows, 'c1')} withFilters={false} />,
        );

        await user.click(screen.getByRole('button', { name: 'Load more' }));
        act(() => {
            lastOptions().onNetworkError?.(new Error('offline'));
        });
        rerender(
            <Table
                data={cursorEnvelope([rows[0]], null)}
                withFilters={false}
            />,
        );
        expect(screen.getAllByRole('row')).toHaveLength(2);
    });
});

describe('DataTable: narrow screens and selection', () => {
    it('below 768 px rows become cards with the priority columns', async () => {
        stubWidth(true);
        const { container } = renderKit(<Table data={pageEnvelope()} />);

        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        const list = screen.getByRole('list', { name: 'Consults' });
        const cards = within(list).getAllByRole('listitem');

        expect(cards).toHaveLength(2);
        expect(within(cards[0]).getByText('Farid Ahmed')).toBeInTheDocument();
        expect(within(cards[0]).getByText('open')).toBeInTheDocument();
        expect(within(cards[0]).queryByText('300')).not.toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('a card leaves out a line that is empty for this row; the table keeps the cell', () => {
        const withFee = columns.map((column) =>
            column.key === 'fee'
                ? {
                      ...column,
                      priority: 3,
                      isEmpty: (row: Row) => row.fee === 300,
                  }
                : column,
        );
        const table = () => (
            <DataTable
                prop="items"
                data={pageEnvelope()}
                columns={withFee}
                caption="Consults"
                getRowId={(row) => row.id}
            />
        );
        stubWidth(true);
        const { unmount } = renderKit(table());
        const cards = screen.getAllByRole('listitem');

        expect(within(cards[0]).queryByText('Amount')).toBeNull();
        expect(within(cards[0]).queryByText('300')).toBeNull();
        expect(within(cards[1]).getByText('Amount')).toBeInTheDocument();
        expect(within(cards[1]).getByText('1250')).toBeInTheDocument();

        unmount();
        stubWidth(false);
        renderKit(table());
        expect(screen.getByRole('cell', { name: '300' })).toBeInTheDocument();
    });

    it('cards offer the sort as a choice', async () => {
        stubWidth(true);
        const user = userEvent.setup();
        renderKit(<Table data={pageEnvelope()} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Sort by' }),
            '-fee',
        );
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: '-fee' },
            expect.anything(),
        );
    });

    it('selects rows with labelled checkboxes, all on the page at once, with a live count', async () => {
        const user = userEvent.setup();
        const { container } = renderKit(
            <Table data={pageEnvelope()} selectable />,
        );

        await user.click(
            screen.getByRole('checkbox', { name: 'Select Farid Ahmed' }),
        );
        expect(screen.getByRole('status')).toHaveTextContent('1 selected');
        expect(
            screen.getByRole('checkbox', {
                name: 'Select all rows on this page',
            }),
        ).toHaveAttribute('aria-checked', 'mixed');
        expect(
            screen.getByRole('button', { name: 'Suspend' }),
        ).toBeInTheDocument();

        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select all rows on this page',
            }),
        );
        expect(screen.getByRole('status')).toHaveTextContent('2 selected');
        await expectNoAxeViolations(container);

        await user.click(
            screen.getByRole('button', { name: 'Clear selection' }),
        );
        expect(screen.queryByText('2 selected')).not.toBeInTheDocument();
    });

    it('speaks Bangla on bn pages', () => {
        renderKit(<Table data={pageEnvelope()} />, { locale: 'bn' });

        expect(
            screen.getByRole('button', { name: 'পরের পাতা' }),
        ).toBeInTheDocument();
    });
});
