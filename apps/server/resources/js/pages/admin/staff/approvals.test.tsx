// WP-09 security review 19 Dec (FIX-1): a change to an admin account waits for a real second
// admin. The list page and the card on the account's page show each waiting request with only
// the buttons this admin may use; approve and refuse post with no approver id; the staff page
// has no approver picker any more and says that the request will wait. Both languages, Light
// and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    StaffApprovalRow,
    StaffApprovalsPageProps,
    StaffShowPageProps,
} from '@/types/admin-pages';
import StaffApprovals from './approvals';
import StaffShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const theirs: StaffApprovalRow = {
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

const mine: StaffApprovalRow = {
    ...theirs,
    approvalId: 'a2',
    action: 'second_step_reset',
    newPhoneMasked: null,
    isMine: true,
    approveUrl: null,
    refuseUrl: null,
    cancelUrl: '/admin/staff-approvals/a2/cancel',
};

const page = (rows: StaffApprovalRow[]): StaffApprovalsPageProps => ({
    approvals: {
        data: rows,
        meta: { page: 1, limit: 20, total: rows.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    },
});

const showProps: StaffShowPageProps = {
    profile: {
        userId: 'u7',
        displayName: 'Karim Uddin',
        title: null,
        bmdcNumber: null,
        phoneMasked: '*******111',
        status: 'active',
        isSample: false,
        version: 'W/"p1"',
    },
    roles: { codes: ['ADM'], rolesVersion: 'W/"s1"' },
    roleOptions: [],
    secondStep: { method: 'pin', enrolled: true, enrolUntil: null },
    isSelf: false,
    needsApprover: true,
    approvals: [theirs],
    write: { stepUp: true },
    actions: {
        updateProfile: '/admin/staff/u7',
        setBmdc: '/admin/staff/u7/bmdc',
        changePhone: '/admin/staff/u7/phone',
        setRoles: '/admin/staff/u7/roles',
        lock: '/admin/staff/u7/lock',
        unlock: null,
        resetSecondStep: '/admin/staff/u7/reset-second-step',
        reopenInvite: null,
        history: '/admin/staff/u7/history',
        back: '/admin/staff',
        approvals: '/admin/staff-approvals',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff-approvals', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'staff approvals, %s',
    (_name, look) => {
        it('lists each request with the account, who asked and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <StaffApprovals {...page([theirs, mine])} />,
                { locale: look.locale },
            );

            expect(
                screen.getAllByRole('link', { name: 'Karim Uddin' }),
            ).toHaveLength(2);
            expect(screen.getByText('*******222')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('staff approvals', () => {
    it('gives another admin approve and refuse, and the requester only cancel', () => {
        renderKit(<StaffApprovals {...page([theirs, mine])} />);
        const [first, second] = screen.getAllByRole('listitem');

        expect(
            within(first).getByRole('button', { name: 'Approve' }),
        ).toBeInTheDocument();
        expect(
            within(first).getByRole('button', { name: 'Refuse' }),
        ).toBeInTheDocument();
        expect(
            within(first).queryByRole('button', { name: 'Cancel request' }),
        ).toBeNull();
        expect(
            within(second).queryByRole('button', { name: 'Approve' }),
        ).toBeNull();
        expect(
            within(second).getByRole('button', { name: 'Cancel request' }),
        ).toBeInTheDocument();
    });

    it('approves after a confirm, posting nothing but the request url', async () => {
        const user = userEvent.setup();
        renderKit(<StaffApprovals {...page([theirs])} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Approve',
            }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff-approvals/a1/approve',
            {},
            expect.any(Object),
        );
    });

    it('says when nothing waits', () => {
        renderKit(<StaffApprovals {...page([])} />);

        expect(
            screen.getByText('No change waits for a second admin.'),
        ).toBeInTheDocument();
    });
});

describe('staff detail of an admin account', () => {
    beforeEach(() =>
        setAdminPage('/admin/staff/u7', {
            permissions: ['foundation.roles.manage'],
        }),
    );

    it('shows the waiting request on the account and sends a reset with no approver id', async () => {
        const user = userEvent.setup();
        renderKit(<StaffShow {...showProps} />);

        expect(
            screen.getByRole('heading', { name: 'Waiting for a second admin' }),
        ).toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Reset second step' }),
        );
        const dialog = screen.getByRole('alertdialog');
        expect(within(dialog).queryByRole('combobox')).toBeNull();
        expect(
            within(dialog).getByText(
                'This is an admin account: your request will wait until another admin approves it.',
            ),
        ).toBeInTheDocument();
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Lost phone',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Reset second step' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff/u7/reset-second-step',
            { reason: 'Lost phone' },
            expect.any(Object),
        );
    });
});
