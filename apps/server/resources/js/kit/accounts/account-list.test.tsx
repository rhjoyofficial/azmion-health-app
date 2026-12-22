// The list plumbing of an Account page with a `Paginated<T>` prop (plan-WP-06 decision 24, R6):
// the server pages the rows; this only asks for the next page with the ListQuery names, through one
// router.get with `only: [prop]`. Page mode shows the kit Pagination when there is more than one
// page; cursor mode shows "Load more". A failed visit is an error block with "Try again".
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Paginated } from '@/kit/data/list-query';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { useAccountList } from './account-list';
import { looks, useLooks, wear } from '@/kit/test/accounts';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

type Row = { id: string; name: string };

const rows: Row[] = [
    { id: 'a', name: 'First' },
    { id: 'b', name: 'Second' },
];

function paged(page: number, lastPage: number): Paginated<Row> {
    return {
        data: rows,
        meta: { page, limit: 20, total: lastPage * 20, last_page: lastPage },
        links: {},
    };
}

function cursor(next: string | null): Paginated<Row> {
    return {
        data: rows,
        meta: { limit: 20, has_more: next !== null, next_cursor: next },
        links: {},
    };
}

function Harness({ data }: { data: Paginated<Row> }) {
    const list = useAccountList('entries', data, { filters: ['person'] });

    return (
        <main>
            <ul>
                {list.rows.map((row) => (
                    <li key={row.id}>{row.name}</li>
                ))}
            </ul>
            <button
                type="button"
                onClick={() => list.visit({ filters: { person: 'p2' } })}
            >
                Only p2
            </button>
            {list.failed ? (
                <button type="button" onClick={list.retry}>
                    failed, retry
                </button>
            ) : null}
            <output>{JSON.stringify(list.state.filters)}</output>
            {list.footer}
        </main>
    );
}

type Callbacks = {
    onStart?: () => void;
    onFinish?: () => void;
    onNetworkError?: () => false;
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/app/account/access-log?filter[person]=p1');
});

describe.each(looks)('useAccountList, %s, %s', (locale, theme) => {
    it('has no axe violation with pages and with "Load more"', async () => {
        wear(theme);

        const first = renderKit(<Harness data={paged(2, 5)} />, { locale });

        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(<Harness data={cursor('next-1')} />, {
            locale,
        });

        await expectNoAxeViolations(second.container);
    });
});

describe('useAccountList', () => {
    it('gives the rows of the page and no pager for a single page', () => {
        renderKit(<Harness data={paged(1, 1)} />);

        expect(screen.getByText('First')).toBeVisible();
        expect(screen.getByText('Second')).toBeVisible();
        expect(screen.queryByRole('navigation')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    });

    it('tells the state of the list from the page URL, which a partial reload always brings', () => {
        const view = renderKit(<Harness data={paged(1, 1)} />);

        expect(screen.getByText('{"person":"p1"}')).toBeVisible();

        setPageProps({}, '/app/account/access-log');
        view.rerender(<Harness data={cursor(null)} />);

        expect(screen.getByText('{}')).toBeVisible();
    });

    it('asks for the next page with the filters of the URL kept, only this prop', async () => {
        const user = userEvent.setup();
        renderKit(<Harness data={paged(1, 3)} />);

        await user.click(screen.getByRole('button', { name: 'Next page' }));

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]?.[0]).toBe('/app/account/access-log');
        expect(get.mock.calls[0]?.[1]).toEqual({
            filter: { person: 'p1' },
            page: 2,
        });
        expect(get.mock.calls[0]?.[2]).toMatchObject({
            only: ['entries'],
            preserveScroll: true,
        });
    });

    it('a filter change goes back to the first page', async () => {
        const user = userEvent.setup();
        setPageProps({}, '/app/account/access-log?page=3');
        renderKit(<Harness data={paged(3, 3)} />);

        await user.click(screen.getByRole('button', { name: 'Only p2' }));

        expect(get.mock.calls[0]?.[1]).toEqual({ filter: { person: 'p2' } });
    });

    it('asks for more rows with the cursor in cursor mode', async () => {
        const user = userEvent.setup();
        renderKit(<Harness data={cursor('next-1')} />);

        await user.click(screen.getByRole('button', { name: 'Load more' }));

        expect(get.mock.calls[0]?.[0]).toBe('/app/account/access-log');
        expect(get.mock.calls[0]?.[1]).toEqual({
            filter: { person: 'p1' },
            cursor: 'next-1',
        });
    });

    it('shows no "Load more" when the cursor list has ended', () => {
        renderKit(<Harness data={cursor(null)} />);

        expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    });

    it('says when a visit failed and can try again', async () => {
        const user = userEvent.setup();
        renderKit(<Harness data={paged(1, 3)} />);

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        act(() => {
            (get.mock.calls[0]![2] as Callbacks).onNetworkError?.();
        });

        await user.click(screen.getByRole('button', { name: 'failed, retry' }));

        expect(reload).toHaveBeenCalledTimes(1);
        expect(reload.mock.calls[0]?.[0]).toMatchObject({ only: ['entries'] });
    });
});
