// WP-09 follow-ups after the merge (21 Dec 2026), item 2: the Waiting approvals page did not
// show that a request's requester is locked or no longer an admin, so an approver pressed
// Approve and got a refusal. The server decides it (requesterInactive on each row, with
// approveUrl null); the row says why in bn and en, offers no Approve, and keeps Refuse.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    StaffApprovalRow,
    StaffApprovalsPageProps,
} from '@/types/admin-pages';
import StaffApprovals from './approvals';

const LINE = {
    en: 'The admin who asked for this is locked or is no longer an admin, so it cannot be approved. You can refuse it.',
    bn: 'যিনি এটি চেয়েছেন সেই অ্যাডমিনের অ্যাকাউন্ট লক করা, বা তিনি এখন আর অ্যাডমিন নন। তাই এটি অনুমোদন দেওয়া যাবে না, তবে প্রত্যাখ্যান করা যাবে।',
};

const BUTTONS = {
    en: { approve: 'Approve', refuse: 'Refuse' },
    bn: { approve: 'অনুমোদন দিন', refuse: 'প্রত্যাখ্যান করুন' },
};

const open: StaffApprovalRow = {
    approvalId: 'a1',
    action: 'staff_roles_admin_grant',
    targetUserId: 'u7',
    targetName: 'Karim Uddin',
    targetUrl: '/admin/staff/u7',
    requestedByName: 'Nadia Rahman',
    reason: 'Night shift lead',
    newPhoneMasked: null,
    roleCodes: ['ADM', 'OPS'],
    isMine: false,
    createdAt: '2027-01-15T12:00:00+06:00',
    expiresAt: '2027-01-15T13:00:00+06:00',
    approveUrl: '/admin/staff-approvals/a1/approve',
    refuseUrl: '/admin/staff-approvals/a1/refuse',
    cancelUrl: null,
    requesterInactive: false,
};

// As the server sends it: the requester is locked or holds no ADM, so Approve is closed.
const closed: StaffApprovalRow = {
    ...open,
    approvalId: 'a2',
    action: 'staff_phone_change',
    targetUserId: 'u8',
    targetName: 'Salma Begum',
    targetUrl: '/admin/staff/u8',
    newPhoneMasked: '*******222',
    roleCodes: null,
    approveUrl: null,
    refuseUrl: '/admin/staff-approvals/a2/refuse',
    requesterInactive: true,
};

const page = (rows: StaffApprovalRow[]): StaffApprovalsPageProps => ({
    approvals: {
        data: rows,
        meta: { page: 1, limit: 20, total: rows.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    },
});

const rowsOfPage = () =>
    within(screen.getByRole('main')).getAllByRole('listitem');

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff-approvals', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(['en', 'bn'] as const)(
    'staff approvals, a requester who is no active admin, %s',
    (locale) => {
        it('says why on that row, offers no Approve there, keeps Refuse; the other row is unchanged', async () => {
            const { container } = renderKit(
                <StaffApprovals {...page([open, closed])} />,
                { locale },
            );
            const [first, second] = rowsOfPage();

            expect(within(second).getByText(LINE[locale])).toBeInTheDocument();
            expect(
                within(second).queryByRole('button', {
                    name: BUTTONS[locale].approve,
                }),
            ).toBeNull();
            expect(
                within(second).getByRole('button', {
                    name: BUTTONS[locale].refuse,
                }),
            ).toBeInTheDocument();

            expect(within(first).queryByText(LINE[locale])).toBeNull();
            expect(
                within(first).getByRole('button', {
                    name: BUTTONS[locale].approve,
                }),
            ).toBeInTheDocument();
            expect(
                within(first).getByRole('button', {
                    name: BUTTONS[locale].refuse,
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('staff approvals, a requester who is no active admin', () => {
    it('keeps Approve closed on that row even when a url came along', () => {
        renderKit(
            <StaffApprovals
                {...page([
                    {
                        ...closed,
                        approveUrl: '/admin/staff-approvals/a2/approve',
                    },
                ])}
            />,
        );
        const [row] = rowsOfPage();

        expect(within(row).getByText(LINE.en)).toBeInTheDocument();
        expect(
            within(row).queryByRole('button', { name: 'Approve' }),
        ).toBeNull();
        expect(
            within(row).getByRole('button', { name: 'Refuse' }),
        ).toBeInTheDocument();
    });
});
