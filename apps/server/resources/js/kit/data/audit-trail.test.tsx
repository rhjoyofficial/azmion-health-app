import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { I18nProvider } from '@/kit/i18n/i18n';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { AuditTrail } from './audit-trail';
import type { AuditEntry } from './audit-trail';
import type { Paginated } from './list-query';

const entries: AuditEntry[] = [
    {
        id: 'a2',
        occurred_at: '2027-01-15T14:05:00.000Z',
        action: 'booking.cancelled',
        actor: { kind: 'user', label: '1a2b3c4d', role: 'caregiver' },
        acting_for: '0194b3a0-0000-7000-8000-0000000000dd',
        reason: 'patient asked',
        changes: [
            { field: 'fee_taka', kind: 'clear', before: 1250, after: 0 },
            { field: 'phone', kind: 'hidden', before: null, after: null },
            { field: 'is_paid', kind: 'clear', before: true, after: false },
            { field: 'note', kind: 'clear', before: null, after: '<b>hi</b>' },
        ],
    },
    {
        id: 'a1',
        occurred_at: '2027-01-15T06:00:00.000Z',
        action: 'booking.created',
        actor: { kind: 'system', label: null, role: null },
        acting_for: null,
        reason: null,
        changes: [],
    },
];

function envelope(
    data: AuditEntry[],
    next: string | null,
): Paginated<AuditEntry> {
    return {
        data,
        meta: { limit: 20, has_more: next !== null, next_cursor: next },
        links: { next: null },
    };
}

const mockedRouter = vi.mocked(router);
// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const get = mockedRouter.get;
// oxlint-disable-next-line typescript/unbound-method
const reload = mockedRouter.reload;

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/admin/bookings/b1');
});

describe('AuditTrail', () => {
    it('shows when, who, what, the changed field names, the reason and acting-for', async () => {
        const { container } = renderKit(
            <AuditTrail
                prop="history"
                data={envelope(entries, null)}
                actionLabel={(action) =>
                    action === 'booking.cancelled'
                        ? 'Booking cancelled'
                        : action
                }
                fieldLabel={(field) => (field === 'fee_taka' ? 'Fee' : field)}
            />,
        );
        const items = within(
            screen.getByRole('list', { name: 'History' }),
        ).getAllByRole('listitem');

        expect(items).toHaveLength(2);
        const first = items[0];
        expect(
            within(first).getByText('Booking cancelled'),
        ).toBeInTheDocument();
        expect(
            within(first).getByText('15/01/2027 8:05 pm'),
        ).toBeInTheDocument();
        expect(first.querySelector('time')).toHaveAttribute(
            'dateTime',
            '2027-01-15T14:05:00.000Z',
        );
        expect(within(first).getByText('1a2b3c4d')).toBeInTheDocument();
        expect(within(first).getByText('caregiver')).toBeInTheDocument();
        expect(within(first).getByText(/Acting for/)).toBeInTheDocument();
        expect(within(first).getByText('patient asked')).toBeInTheDocument();
        expect(within(first).getByText('Fee')).toBeInTheDocument();
        expect(within(first).getByText('1,250 to 0')).toBeInTheDocument();
        expect(within(first).getByText('phone')).toBeInTheDocument();
        expect(within(first).getByText('changed')).toBeInTheDocument();
        expect(within(first).getByText('yes to no')).toBeInTheDocument();
        expect(
            within(first).getByText('empty to <b>hi</b>'),
        ).toBeInTheDocument();
        expect(first.querySelector('b')).toBeNull();
        expect(within(items[1]).getByText('System')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('keeps the server order (newest first) and never sorts in the browser', () => {
        renderKit(
            <AuditTrail
                prop="history"
                data={envelope([...entries].reverse(), null)}
            />,
        );
        const actions = screen
            .getAllByRole('listitem')
            .map((item) => item.getAttribute('data-action'));

        expect(actions).toEqual(['booking.created', 'booking.cancelled']);
    });

    it('loading, empty and error states', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <AuditTrail prop="history" data={undefined} />,
        );
        expect(screen.getByRole('status')).toHaveAttribute('aria-busy', 'true');

        const wrap = (ui: ReactElement) => (
            <I18nProvider
                locale="en"
                messages={messagesFor('en')}
                digits="latin"
                grouping="lakh"
            >
                {ui}
            </I18nProvider>
        );
        rerender(wrap(<AuditTrail prop="history" data={envelope([], null)} />));
        expect(screen.getByText('No history yet')).toBeInTheDocument();

        rerender(wrap(<AuditTrail prop="history" data={null} />));
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Could not load the history',
        );
        await user.click(screen.getByRole('button', { name: 'Try again' }));
        expect(reload).toHaveBeenLastCalledWith(
            expect.objectContaining({ only: ['history'] }),
        );
    });

    it('"Load more" asks for the next cursor of only this prop and appends', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <AuditTrail prop="history" data={envelope([entries[0]], 'n1')} />,
        );

        await user.click(screen.getByRole('button', { name: 'Load more' }));
        expect(get).toHaveBeenLastCalledWith(
            '/admin/bookings/b1',
            { cursor: 'n1' },
            expect.objectContaining({ only: ['history'], preserveUrl: true }),
        );

        act(() => {
            rerender(
                <I18nProvider
                    locale="en"
                    messages={messagesFor('en')}
                    digits="latin"
                    grouping="lakh"
                >
                    <AuditTrail
                        prop="history"
                        data={envelope([entries[1]], null)}
                    />
                </I18nProvider>,
            );
        });
        expect(screen.getAllByRole('listitem')).toHaveLength(2);
        expect(
            screen.queryByRole('button', { name: 'Load more' }),
        ).not.toBeInTheDocument();
    });

    it('follows Bangla digits', () => {
        renderKit(
            <AuditTrail prop="history" data={envelope([entries[0]], null)} />,
            {
                locale: 'bn',
                digits: 'bangla',
            },
        );

        expect(screen.getByText('১৫/০১/২০২৭ ৮:০৫ pm')).toBeInTheDocument();
        expect(screen.getByText('১,২৫০ থেকে ০')).toBeInTheDocument();
    });
});
