// Two additions to the DataTable (review RW8E2). The filter kind `date` (M6): one day, typed or
// picked, sent as filter[name]=YYYY-MM-DD only when it is a real date. And the box around a table
// that is wider than its place (M13): it takes the keyboard focus, as a region named by the
// caption, only while it really scrolls; a table that fits adds no stop.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { pageOf } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { DataTable } from './data-table';
import type { Column, FilterDef } from './data-table';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

type Row = { id: string; name: string };

const columns: Column<Row>[] = [
    { key: 'name', header: 'Name', cell: (row) => row.name },
];
const filters: FilterDef[] = [
    { kind: 'date', name: 'from', label: 'From' },
    { kind: 'date', name: 'to', label: 'Until' },
];

function Table() {
    return (
        <DataTable
            prop="items"
            data={pageOf<Row>([{ id: '1', name: 'Amina' }])}
            columns={columns}
            filters={filters}
            caption="Consents"
            getRowId={(row) => row.id}
        />
    );
}

const box = (name: string) => screen.getByRole('textbox', { name });

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/admin/items');
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('DataTable: the filter kind date', () => {
    it('sends one whole day as YYYY-MM-DD, and nothing while it is typed', async () => {
        const user = userEvent.setup();
        setPageProps({}, '/admin/items?filter[to]=2026-12-31&page=3');
        const { container } = renderKit(<Table />);

        await user.type(box('From'), '01/12/202');
        expect(get).not.toHaveBeenCalled();
        await user.type(box('From'), '6');

        expect(get).toHaveBeenCalledExactlyOnceWith(
            '/admin/items',
            { filter: { from: '2026-12-01', to: '2026-12-31' } },
            expect.objectContaining({ only: ['items'] }),
        );
        await expectNoAxeViolations(container);
    });

    it('shows the day of the address, and an emptied box takes the filter away', async () => {
        const user = userEvent.setup();
        setPageProps({}, '/admin/items?filter[from]=2026-12-01');
        renderKit(<Table />);

        expect(box('From')).toHaveValue('01/12/2026');
        expect(box('Until')).toHaveValue('');
        await user.clear(box('From'));

        expect(get).toHaveBeenCalledExactlyOnceWith(
            '/admin/items',
            {},
            expect.anything(),
        );
    });

    it('a day that does not exist is not sent and says so', async () => {
        const user = userEvent.setup();
        renderKit(<Table />);

        await user.type(box('From'), '31/02/2026');
        await user.tab();

        expect(get).not.toHaveBeenCalled();
        expect(box('From')).toBeInvalid();
        expect(box('From')).toHaveAccessibleDescription(
            /This date does not exist\. Check the day and the month\./,
        );
    });

    it('Clear takes every day away and empties the boxes', async () => {
        const user = userEvent.setup();
        setPageProps(
            {},
            '/admin/items?filter[from]=2026-12-01&filter[to]=2026-12-31',
        );
        const { rerender } = renderKit(<Table />);

        await user.click(screen.getByRole('button', { name: 'Clear' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            {},
            expect.anything(),
        );
        setPageProps({}, '/admin/items');
        rerender(<Table />);

        expect(box('From')).toHaveValue('');
        expect(box('Until')).toHaveValue('');
    });
});

describe('DataTable: a table wider than its place', () => {
    let width = 0;
    const watchers: (() => void)[] = [];

    /** The table needs 900 px; the box has `width`. */
    function measured() {
        vi.spyOn(
            HTMLElement.prototype,
            'scrollWidth',
            'get',
        ).mockImplementation(() => 900);
        vi.spyOn(
            HTMLElement.prototype,
            'clientWidth',
            'get',
        ).mockImplementation(() => width);
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(tell: () => void) {
                    watchers.push(tell);
                }
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
    }

    beforeEach(() => {
        watchers.length = 0;
        // jsdom has both only on Element.
        for (const name of ['scrollWidth', 'clientWidth']) {
            Object.defineProperty(HTMLElement.prototype, name, {
                configurable: true,
                get: () => 0,
            });
        }
    });

    afterEach(() => {
        for (const name of ['scrollWidth', 'clientWidth']) {
            Reflect.deleteProperty(HTMLElement.prototype, name);
        }
    });

    it('takes the keyboard focus as a region with the name of the table', async () => {
        width = 600;
        measured();
        const { container } = renderKit(<Table />);

        expect(
            screen.getByRole('region', { name: 'Consents' }),
        ).toHaveAttribute('tabindex', '0');
        await expectNoAxeViolations(container);
    });

    it('adds no stop when the table fits, and follows a change of the width', () => {
        width = 900;
        measured();
        renderKit(<Table />);
        expect(screen.queryByRole('region', { name: 'Consents' })).toBeNull();

        width = 600;
        act(() => watchers.forEach((tell) => tell()));
        expect(
            screen.getByRole('region', { name: 'Consents' }),
        ).toBeInTheDocument();

        width = 900;
        act(() => watchers.forEach((tell) => tell()));
        expect(screen.queryByRole('region', { name: 'Consents' })).toBeNull();
    });
});
