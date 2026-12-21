// The owner's decision B (21 Dec 2026): giving ADM, or a role that edits roles, waits for a
// second admin whenever another usable admin exists. The staff page says so before the save
// (the role option carries waitsForSecondAdmin) and, while the request is open, shows in the
// roles card that the save waits, with the role codes and a link to the request. The Waiting
// approvals page names the change and shows the role codes asked for. Both languages, axe clean.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { approvalsProps, staffShow } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { StaffApprovalRow, StaffRoleOption } from '@/types/admin-pages';
import StaffApprovals from './approvals';
import StaffShow from './show';

const grant: StaffApprovalRow = {
    approvalId: 'a9',
    action: 'staff_roles_admin_grant',
    targetUserId: 'u001',
    targetName: 'Nadia Rahman',
    targetUrl: '/admin/staff/u001',
    requestedByName: 'Rafiq Hasan',
    reason: 'Night shift lead',
    newPhoneMasked: null,
    roleCodes: ['ADM', 'OPS'],
    isMine: false,
    createdAt: '2026-12-21T12:00:00+06:00',
    expiresAt: '2026-12-21T13:00:00+06:00',
    approveUrl: '/admin/staff-approvals/a9/approve',
    refuseUrl: '/admin/staff-approvals/a9/refuse',
    cancelUrl: null,
};

const options: StaffRoleOption[] = [
    {
        code: 'ADM',
        nameBn: 'অ্যাডমিন',
        nameEn: 'Admin',
        needsEnrolment: true,
        waitsForSecondAdmin: true,
    },
    {
        code: 'OPS',
        nameBn: 'অপারেশনস স্টাফ',
        nameEn: 'Operations staff',
        needsEnrolment: false,
        waitsForSecondAdmin: false,
    },
    {
        code: 'FIN',
        nameBn: 'ফাইন্যান্স স্টাফ',
        nameEn: 'Finance staff',
        needsEnrolment: false,
        waitsForSecondAdmin: false,
    },
];

const WAITS_EN =
    'This role gives admin power. Another admin must approve it; nothing changes until then.';

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff/u001', {
        permissions: ['foundation.roles.manage'],
    });
});

describe('roles that wait for a second admin, on the staff page', () => {
    it('says before the save that giving ADM waits for another admin, and not for a plain role', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...staffShow({ roleOptions: options })} />);

        await user.click(
            screen.getByRole('button', { name: 'Give role: Admin' }),
        );
        expect(
            within(screen.getByRole('alertdialog')).getByText(WAITS_EN),
        ).toBeInTheDocument();
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Cancel',
            }),
        );

        await user.click(
            screen.getByRole('button', { name: 'Give role: Finance staff' }),
        );
        expect(
            within(screen.getByRole('alertdialog')).queryByText(WAITS_EN),
        ).toBeNull();
    });

    it('shows in the roles card that the save waits, with the codes and a link to the request (en)', async () => {
        const { container } = renderKit(
            <StaffShow
                {...staffShow({ roleOptions: options, approvals: [grant] })}
            />,
            { locale: 'en' },
        );

        expect(
            screen.getByText('Waiting for a second admin: ADM, OPS'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'See the request' }),
        ).toHaveAttribute('href', '/admin/staff-approvals#approval-a9');
        await expectNoAxeViolations(container);
    });

    it('says it in Bangla too', () => {
        renderKit(
            <StaffShow
                {...staffShow({ roleOptions: options, approvals: [grant] })}
            />,
            { locale: 'bn' },
        );

        expect(
            screen.getByText('দ্বিতীয় অ্যাডমিনের অপেক্ষায়: ADM, OPS'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'অনুরোধ দেখুন' }),
        ).toBeInTheDocument();
    });

    it('shows no waiting line when no roles request is open', () => {
        renderKit(<StaffShow {...staffShow({ roleOptions: options })} />);

        expect(screen.queryByText(/^Waiting for a second admin: /)).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'See the request' }),
        ).toBeNull();
    });
});

describe('roles that wait for a second admin, on the Waiting approvals page', () => {
    it('names the change and shows the role codes asked for (en), axe clean', async () => {
        setAdminPage('/admin/staff-approvals', {
            permissions: ['foundation.roles.manage'],
        });
        const { container } = renderKit(
            <StaffApprovals {...approvalsProps([grant])} />,
            { locale: 'en' },
        );
        const row = within(screen.getByRole('main')).getByRole('listitem');

        expect(
            within(row).getByText('New roles with admin power'),
        ).toBeInTheDocument();
        expect(
            within(row).getByText('Roles asked for: ADM, OPS'),
        ).toBeInTheDocument();
        expect(row).toHaveAttribute('id', 'approval-a9');
        await expectNoAxeViolations(container);
    });

    it('says it in Bangla too', () => {
        setAdminPage('/admin/staff-approvals', {
            permissions: ['foundation.roles.manage'],
        });
        renderKit(<StaffApprovals {...approvalsProps([grant])} />, {
            locale: 'bn',
        });

        expect(screen.getByText('অ্যাডমিন ক্ষমতাসহ নতুন দায়িত্ব')).toBeInTheDocument();
        expect(
            screen.getByText('যে দায়িত্ব চাওয়া হয়েছে: ADM, OPS'),
        ).toBeInTheDocument();
    });
});
