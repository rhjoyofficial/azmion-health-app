// AD-53 and AD-55 (plan-WP-24 decisions 6 to 11): the report with its days, its rows and its sums, and the files, in both languages,
// Light and Night, axe clean. A cell that did not arrive says that it is not shown; a file is ordered with the question of the page.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AdminReportPage, ReportFileRow } from '@/types/report-pages';
import ReportFiles from './files';
import AdminReport from './show';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

const FIELD = '01900000-0000-7000-8000-000000000001';

const page: AdminReportPage = {
    report: 'money',
    reports: [
        { key: 'money', url: '/admin/reports/money' },
        { key: 'payouts', url: '/admin/reports/payouts' },
    ],
    onlyMonths: false,
    from: '2027-01-01',
    to: '2027-01-15',
    maxDays: 366,
    minCell: null,
    choices: [
        {
            part: 'field',
            value: FIELD,
            options: [{ value: FIELD, label: 'Skin' }],
        },
    ],
    columns: [
        { key: 'day', unit: 'day', adds: false },
        { key: 'field', unit: null, adds: false },
        { key: 'paid', unit: 'taka', adds: true },
        { key: 'back', unit: 'taka', adds: true },
    ],
    asOf: '2027-01-15T08:05:00Z',
    rows: [
        { day: '2027-01-14', field: 'Skin', paid: 125000, back: 0 },
        { day: '2027-01-15', field: null, paid: 500, back: 250 },
    ],
    hasMore: true,
    sums: { paid: 125500, back: 250 },
    now: [
        { key: 'dues', unit: 'taka', value: 300 },
        { key: 'tokens', unit: 'count', value: 42 },
    ],
    orderUrl: '/admin/exports',
};

const months: AdminReportPage = {
    ...page,
    report: 'consults',
    reports: [{ key: 'consults', url: '/admin/reports/consults' }],
    onlyMonths: true,
    from: '2026-12-01',
    to: '2026-12-31',
    minCell: 5,
    choices: [],
    columns: [
        { key: 'month', unit: 'month', adds: false },
        { key: 'field', unit: null, adds: false },
        { key: 'done', unit: 'count', adds: true },
        { key: 'wait_average', unit: 'seconds', adds: false },
    ],
    rows: [
        { month: '2026-12', field: 'Skin', done: 12, wait_average: 185 },
        { month: '2026-12', field: 'Heart' },
    ],
    hasMore: false,
    sums: { done: 21 },
    now: [],
    orderUrl: null,
};

const file = (more: Partial<ReportFileRow> = {}): ReportFileRow => ({
    id: '01900000-0000-7000-8000-0000000000aa',
    report: 'money',
    from: '2027-01-01',
    to: '2027-01-15',
    format: 'xlsx',
    state: 'ready',
    failedReason: null,
    orderedAt: '2027-01-15T08:05:00Z',
    asOf: '2027-01-15T08:05:10Z',
    rows: 1200,
    expiresAt: '2027-01-22T08:05:10Z',
    url: '/admin/exports/01900000-0000-7000-8000-0000000000aa/file',
    ...more,
});

const files = (...data: ReportFileRow[]) => ({
    files: {
        data,
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
});

beforeEach(() => {
    vi.clearAllMocks();
    vi.useRealTimers();
    setAdminPage('/admin/reports/money', {
        permissions: ['admin.reports.run', 'admin.reports.export'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the reports, %s',
    (_name, look) => {
        it.each([
            ['with rows', <AdminReport key="rows" {...page} />],
            ['of months', <AdminReport key="months" {...months} />],
            ['nothing', <AdminReport key="none" {...page} rows={[]} />],
            [
                'as files',
                <ReportFiles
                    key="files"
                    {...files(
                        file(),
                        file({
                            id: 'b',
                            state: 'failed',
                            failedReason: 'too_many_rows',
                            url: null,
                            rows: null,
                            expiresAt: null,
                        }),
                    )}
                />,
            ],
        ])('%s: no axe violation', async (_what, ui) => {
            applyTheme(look.theme);
            const { container } = renderKit(ui, { locale: look.locale });

            await expectNoAxeViolations(container);
        });
    },
);

describe('a report', () => {
    it('writes each cell by its unit and the sums as the last row', () => {
        renderKit(<AdminReport {...page} />);
        const rows = within(screen.getByRole('table')).getAllByRole('row');
        const cells = (row: HTMLElement) =>
            Array.from(row.children, (cell) => cell.textContent);

        expect(rows).toHaveLength(4);
        expect(cells(rows[1]!)).toEqual([
            '14/01/2027',
            'Skin',
            '1,25,000৳',
            '0৳',
        ]);
        expect(cells(rows[2]!)).toEqual(['15/01/2027', '', '500৳', '250৳']);
        expect(rows[3]).toHaveTextContent('Sum1,25,500৳250৳');
        expect(
            screen.getByText('As of 15/01/2027 2:05 pm'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('The first 2 rows. The file holds all of them.'),
        ).toBeInTheDocument();
        expect(screen.getByText('Open at this moment')).toBeInTheDocument();
        expect(screen.getByText('42')).toBeInTheDocument();
    });

    it('writes money below zero: on a day that gave back more than came in', () => {
        renderKit(
            <AdminReport
                {...page}
                rows={[
                    { day: '2027-01-14', field: 'Skin', paid: -1250, back: 0 },
                ]}
                sums={{ paid: -1250, back: 0 }}
            />,
        );

        expect(screen.getAllByText('-1,250৳')).toHaveLength(2);
    });

    it('says of a hidden cell and a hidden sum that it is not shown, and of none nothing', () => {
        renderKit(<AdminReport {...months} sums={{}} />);
        const rows = within(screen.getByRole('table')).getAllByRole('row');

        expect(rows[1]).toHaveTextContent('12/2026Skin123 min 5 s');
        expect(rows[2]).toHaveTextContent('12/2026HeartNot shownNot shown');
        expect(rows[3]).toHaveTextContent('SumNot shown');
        expect(
            screen.getByText(/sums of whole months that are over/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Order as/ })).toBeNull();
    });

    it('asks for other days and another choice', async () => {
        const user = userEvent.setup();
        renderKit(<AdminReport {...page} />);
        const from = screen.getByRole('textbox', { name: 'From' });
        await user.clear(from);
        await user.type(from, '05/01/2027');
        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Speciality' }),
            'All',
        );
        await user.click(screen.getByRole('button', { name: 'Show' }));

        expect(get).toHaveBeenCalledWith(
            '/admin/reports/money',
            { from: '2027-01-05', to: '2027-01-15', only: {} },
            expect.any(Object),
        );
    });

    it('offers whole months that are over, and sends their first and last day', async () => {
        const user = userEvent.setup();
        renderKit(<AdminReport {...months} />);
        const to = screen.getByRole('combobox', { name: 'Until month' });

        expect(
            within(to)
                .getAllByRole('option')
                .slice(0, 2)
                .map((one) => one.textContent),
        ).toEqual(['12/2026', '11/2026']);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'From month' }),
            '11/2026',
        );
        await user.selectOptions(to, '11/2026');
        await user.click(screen.getByRole('button', { name: 'Show' }));

        expect(get).toHaveBeenCalledWith(
            '/admin/reports/consults',
            { from: '2026-11-01', to: '2026-11-30', only: {} },
            expect.any(Object),
        );
    });

    it('orders a file with the question the page was answered for', async () => {
        renderKit(<AdminReport {...page} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Order as Excel' }),
        );

        const sent = [...visit.mock.calls, ...post.mock.calls];
        expect(JSON.stringify(sent)).toContain('"format":"xlsx"');
        expect(JSON.stringify(sent)).toContain(`"only":{"field":"${FIELD}"}`);
        expect(JSON.stringify(sent)).toContain('/admin/exports');
    });
});

describe('the files', () => {
    it('opens a file that is ready and says until when it is there', () => {
        renderKit(<ReportFiles {...files(file())} />);

        expect(
            screen.getAllByRole('link', {
                name: 'Open Money, 01/01/2027 to 15/01/2027',
            })[0],
        ).toHaveAttribute('href', file().url);
        expect(
            screen.getAllByText('1,200 rows, until 22/01/2027 2:05 pm')[0],
        ).toBeInTheDocument();
    });

    it('says why there is none', () => {
        renderKit(
            <ReportFiles
                {...files(
                    file({
                        state: 'failed',
                        failedReason: 'too_many_rows',
                        url: null,
                        rows: null,
                        expiresAt: null,
                    }),
                )}
            />,
        );

        expect(
            screen.getAllByText('Too many rows. Choose fewer days.')[0],
        ).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /^Open Money/ })).toBeNull();
    });

    it('asks again while one is being made, and only then', () => {
        vi.useFakeTimers();
        const { rerender } = renderKit(
            <ReportFiles
                {...files(
                    file({ state: 'running', url: null, expiresAt: null }),
                )}
            />,
        );
        vi.advanceTimersByTime(5000);
        expect(reload).toHaveBeenCalledTimes(1);

        rerender(<ReportFiles {...files(file())} />);
        vi.advanceTimersByTime(20000);
        expect(reload).toHaveBeenCalledTimes(1);
    });
});
