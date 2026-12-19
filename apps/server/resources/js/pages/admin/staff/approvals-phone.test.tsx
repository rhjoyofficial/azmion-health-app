// WP-09 security review 19 Dec, finding on FIX-1: the approver sees only the masked new number,
// so approving a phone change needs the full new number typed by the approver, asked of the staff
// member on a number already known. A second step reset still approves with no number.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type {
    StaffApprovalRow,
    StaffApprovalsPageProps,
} from '@/types/admin-pages';
import StaffApprovals from './approvals';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const phoneRow: StaffApprovalRow = {
    approvalId: 'a1',
    action: 'staff_phone_change',
    targetUserId: 'u7',
    targetName: 'Karim Uddin',
    targetUrl: '/admin/staff/u7',
    requestedByName: 'Nadia Rahman',
    reason: 'Lost SIM',
    newPhoneMasked: '*******222',
    isMine: false,
    createdAt: '2027-01-15T12:00:00+06:00',
    expiresAt: '2027-01-15T13:00:00+06:00',
    approveUrl: '/admin/staff-approvals/a1/approve',
    refuseUrl: '/admin/staff-approvals/a1/refuse',
    cancelUrl: null,
};

const page = (rows: StaffApprovalRow[]): StaffApprovalsPageProps => ({
    approvals: {
        data: rows,
        meta: { page: 1, limit: 20, total: rows.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    },
});

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff-approvals', {
        permissions: ['foundation.roles.manage'],
    });
});

describe('staff approvals, the typed number', () => {
    it('approves a phone change only with the full new number typed by the approver', async () => {
        const user = userEvent.setup();
        renderKit(<StaffApprovals {...page([phoneRow])} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('alertdialog');
        expect(
            within(dialog).getByText(
                'Call the staff member on a number you already know and type the new number they give you.',
            ),
        ).toBeInTheDocument();
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );
        expect(post).not.toHaveBeenCalled();
        expect(
            within(dialog).getByText('Type the full new number.'),
        ).toBeInTheDocument();

        await user.type(
            within(dialog).getByRole('textbox', { name: 'Full new number' }),
            '01922222222',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff-approvals/a1/approve',
            { phone: '+8801922222222' },
            expect.any(Object),
        );
    });

    it('approves a second step reset with no number', async () => {
        const user = userEvent.setup();
        renderKit(
            <StaffApprovals
                {...page([
                    {
                        ...phoneRow,
                        approvalId: 'a3',
                        action: 'second_step_reset',
                        newPhoneMasked: null,
                        approveUrl: '/admin/staff-approvals/a3/approve',
                    },
                ])}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('alertdialog');
        expect(within(dialog).queryByRole('textbox')).toBeNull();
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff-approvals/a3/approve',
            {},
            expect.any(Object),
        );
    });
});
