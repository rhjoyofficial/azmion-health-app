// AD-07 roles list (plan-WP-09 decisions 29, 32): the roles as permission sets, each name in the
// page language; "Duplicate role" copies a staff-kind role (never ADM, never a patient-side role)
// with a code, both names and a reason. Both languages, Light and Night, axe clean.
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
import type { RoleRow, RolesIndexPageProps } from '@/types/admin-pages';
import RolesIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const roles: RoleRow[] = [
    {
        id: 'r-adm',
        code: 'ADM',
        nameBn: 'অ্যাডমিন',
        nameEn: 'Admin',
        accountKind: 'staff',
        isSystem: true,
        holderCount: 2,
        showUrl: '/admin/roles/r-adm',
    },
    {
        id: 'r-ops',
        code: 'OPS',
        nameBn: 'অপারেশনস স্টাফ',
        nameEn: 'Operations staff',
        accountKind: 'staff',
        isSystem: true,
        holderCount: 3,
        showUrl: '/admin/roles/r-ops',
    },
    {
        id: 'r-pat',
        code: 'PAT',
        nameBn: 'রোগী',
        nameEn: 'Patient',
        accountKind: 'patient',
        isSystem: true,
        holderCount: 40,
        showUrl: '/admin/roles/r-pat',
    },
    {
        id: 'r-ops2',
        code: 'OPS2',
        nameBn: 'রাতের অপারেশনস',
        nameEn: 'Night operations',
        accountKind: 'staff',
        isSystem: false,
        holderCount: 0,
        showUrl: '/admin/roles/r-ops2',
    },
];

const props: RolesIndexPageProps = {
    roles: pageOf(roles),
    actions: { duplicate: '/admin/roles' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/roles', { permissions: ['foundation.roles.manage'] });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'roles list, %s',
    (_name, look) => {
        it('has the title, the roles and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<RolesIndex {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Roles and permissions' : 'দায়িত্ব ও অনুমতি',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: en ? 'Duplicate role' : 'দায়িত্বের কপি তৈরি করুন',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', {
                    name: en ? 'Operations staff' : 'অপারেশনস স্টাফ',
                }),
            ).toHaveAttribute('href', '/admin/roles/r-ops');
            await expectNoAxeViolations(container);
        });
    },
);

describe('roles list', () => {
    it('duplicates a staff role with a code, both names and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<RolesIndex {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Duplicate role' }),
        );
        const sheet = screen.getByRole('dialog', { name: 'Duplicate role' });
        const source = within(sheet).getByRole('combobox', {
            name: 'Copy from',
        });

        expect(
            within(source).queryByRole('option', { name: 'Admin (ADM)' }),
        ).toBeNull();
        expect(
            within(source).queryByRole('option', { name: 'Patient (PAT)' }),
        ).toBeNull();

        await user.selectOptions(source, 'r-ops');
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Code' }),
            'OPSN',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Name in English' }),
            'Evening operations',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Name in Bangla' }),
            'সন্ধ্যার অপারেশনস',
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Evening shift',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Create role' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/roles',
            {
                sourceRoleId: 'r-ops',
                code: 'OPSN',
                nameBn: 'সন্ধ্যার অপারেশনস',
                nameEn: 'Evening operations',
                reason: 'Evening shift',
            },
            expect.any(Object),
        );
    });
});
