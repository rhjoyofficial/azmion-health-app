// AD-08 staff list (plan-WP-09 decisions 36 to 38, CR-05): names, masked phones, roles, the
// two-step column "Required (role)", status; Invite staff and the detail link only when the
// server gives them (OPS gets neither); lock and unlock per row with a reason. Both languages,
// Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { StaffIndexPageProps, StaffRow } from '@/types/admin-pages';
import StaffIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const staff: StaffRow[] = [
    {
        userId: 'u1',
        displayName: 'Nadia Rahman',
        title: 'Operations lead',
        phoneMasked: '*******001',
        roles: ['OPS'],
        status: 'active',
        enrolled: true,
        isSample: true,
        showUrl: '/admin/staff/u1',
        lastSignInAt: '2026-12-05T09:02:00+06:00',
    },
    {
        userId: 'u2',
        displayName: 'Kamrul Islam',
        title: null,
        phoneMasked: '*******002',
        roles: ['FIN'],
        status: 'locked',
        enrolled: false,
        isSample: false,
        showUrl: '/admin/staff/u2',
        lastSignInAt: null,
    },
];

const props: StaffIndexPageProps = {
    staff: pageOf(staff),
    filters: { role: null, status: null, q: null },
    roleOptions: [
        {
            code: 'ADM',
            nameBn: 'অ্যাডমিন',
            nameEn: 'Admin',
            needsEnrolment: true,
        },
        {
            code: 'OPS',
            nameBn: 'অপারেশনস স্টাফ',
            nameEn: 'Operations staff',
            needsEnrolment: false,
        },
        {
            code: 'FIN',
            nameBn: 'ফাইন্যান্স স্টাফ',
            nameEn: 'Finance staff',
            needsEnrolment: false,
        },
    ],
    actions: {
        invite: '/admin/staff',
        lock: { u1: '/admin/staff/u1/lock' },
        unlock: { u2: '/admin/staff/u2/unlock' },
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff', {
        permissions: ['foundation.users.lock', 'foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'staff list, %s',
    (_name, look) => {
        it('has the title, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<StaffIndex {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Staff users' : 'স্টাফ ব্যবহারকারী',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: en ? 'Invite staff' : 'স্টাফকে আমন্ত্রণ জানান',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getAllByText(en ? 'Required (role)' : 'বাধ্যতামূলক (দায়িত্ব)'),
            ).toHaveLength(2);
            expect(
                screen.getByText(en ? 'Lock account' : 'অ্যাকাউন্ট লক করুন'),
            ).toBeInTheDocument();
            expect(
                screen.getByText(en ? 'Unlock account' : 'অ্যাকাউন্ট আনলক করুন'),
            ).toBeInTheDocument();
            expect(
                within(screen.getByRole('table')).getByText(
                    en ? 'Operations staff' : 'অপারেশনস স্টাফ',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: 'Nadia Rahman' }),
            ).toHaveAttribute('href', '/admin/staff/u1');
            await expectNoAxeViolations(container);
        });
    },
);

describe('staff list', () => {
    it('operations: no invite and no detail link', () => {
        renderKit(
            <StaffIndex
                {...props}
                staff={pageOf(staff.map((row) => ({ ...row, showUrl: null })))}
                actions={{ ...props.actions, invite: null }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Invite staff' }),
        ).toBeNull();
        expect(screen.queryByRole('link', { name: 'Nadia Rahman' })).toBeNull();
        expect(screen.getByText('Nadia Rahman')).toBeInTheDocument();
    });

    it('names the role of the desk of a partner, which nobody gives here', () => {
        renderKit(
            <StaffIndex
                {...props}
                staff={pageOf([{ ...staff[0]!, roles: ['PU'] }])}
            />,
        );

        expect(screen.getByText('Partner user')).toBeVisible();
        expect(screen.queryByText('PU')).toBeNull();
    });

    it('locks a row with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<StaffIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Left the company',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Lock account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/staff/u1/lock',
            { reason: 'Left the company' },
            expect.any(Object),
        );
    });

    it('opens the invite form', async () => {
        const user = userEvent.setup();
        renderKit(<StaffIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'Invite staff' }));

        expect(
            screen.getByRole('dialog', { name: 'Invite staff' }),
        ).toBeInTheDocument();
    });

    it('no staff yet: the empty state', () => {
        renderKit(<StaffIndex {...props} staff={pageOf([])} />);

        expect(screen.getByText('No staff yet')).toBeInTheDocument();
    });
});
