// AD-08 staff list, Last sign-in (WP-09 step 4, brief-S4 F-A5; Figma AD-08): the time of the
// last sign-in from users.last_login_at (written by WP-07), DD/MM/YYYY and Dhaka time through the
// user's format, and "Not yet" before the first sign-in. Export and the bulk tick column stay out
// (export jobs are WP-24). Both languages, Light and Night, axe clean.
import { screen, within } from '@testing-library/react';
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

const staff: StaffRow[] = [
    {
        userId: 'u1',
        displayName: 'Nadia Rahman',
        title: 'Operations lead',
        phoneMasked: '*******001',
        roles: ['OPS'],
        status: 'active',
        enrolled: true,
        isSample: false,
        showUrl: '/admin/staff/u1',
        lastSignInAt: '2026-12-05T09:02:00+06:00',
    },
    {
        userId: 'u2',
        displayName: 'Kamrul Islam',
        title: null,
        phoneMasked: '*******002',
        roles: ['FIN'],
        status: 'active',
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
    actions: { invite: '/admin/staff', lock: {}, unlock: {} },
};

const words = {
    en: { column: 'Last sign-in', never: 'Not yet' },
    bn: { column: 'শেষ সাইন ইন', never: 'এখনো নয়' },
} as const;

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/staff', {
        permissions: ['foundation.users.lock', 'foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'staff list, last sign-in, %s',
    (_name, look) => {
        it('shows the column, the time of the last sign-in and Not yet, with no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<StaffIndex {...props} />, {
                locale: look.locale,
            });
            const table = screen.getByRole('table');

            expect(
                within(table).getByRole('columnheader', {
                    name: words[look.locale].column,
                }),
            ).toBeInTheDocument();
            const nadia = within(table)
                .getByText('Nadia Rahman')
                .closest('tr') as HTMLElement;
            const kamrul = within(table)
                .getByText('Kamrul Islam')
                .closest('tr') as HTMLElement;
            expect(
                within(nadia).getByText('05/12/2026 9:02 am'),
            ).toBeInTheDocument();
            expect(
                within(kamrul).getByText(words[look.locale].never),
            ).toBeInTheDocument();

            await expectNoAxeViolations(container);
        });
    },
);

describe('staff list, last sign-in', () => {
    it('adds no export button and no bulk tick column (WP-24)', () => {
        renderKit(<StaffIndex {...props} />);

        expect(screen.queryByRole('button', { name: /export/i })).toBeNull();
        expect(
            within(screen.getByRole('table')).queryAllByRole('checkbox'),
        ).toHaveLength(0);
    });
});
