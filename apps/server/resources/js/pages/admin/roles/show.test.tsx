// AD-07 one role's permission set (plan-WP-09 decisions 29 to 33, 55): ticks grouped by module,
// Save sends only the keys to add and to remove with the role version and a reason; the admin
// role is read-only ("Fixed by the permission matrix"); a no-health role never gets health keys;
// a custom unused role can be deleted. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RoleShowPageProps } from '@/types/admin-pages';
import RoleShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: RoleShowPageProps = {
    role: {
        id: 'r-ops',
        code: 'OPS',
        nameBn: 'অপারেশনস স্টাফ',
        nameEn: 'Operations staff',
        accountKind: 'staff',
        isSystem: true,
        holderCount: 3,
        showUrl: '/admin/roles/r-ops',
        basedOn: null,
        noHealthData: false,
        isFixed: false,
    },
    version: 'W/"v1"',
    permissions: [
        {
            key: 'foundation.menus.read_own',
            label: {
                en: 'See own menus and permissions',
                bn: 'নিজের মেনু ও অনুমতি দেখা',
            },
            module: 'M01',
            granted: true,
            touchesHealthData: false,
            protected: true,
            outsideCeiling: false,
            letter: 'A',
        },
        {
            key: 'admin.areas.manage',
            label: { en: 'Manage coverage areas', bn: 'সেবার এলাকা পরিচালনা' },
            module: 'M11',
            granted: true,
            touchesHealthData: false,
            protected: false,
            outsideCeiling: false,
            letter: 'A',
        },
        {
            key: 'settings.edit',
            label: {
                en: 'Edit business settings',
                bn: 'ব্যবসার সেটিংস বদলানো',
            },
            module: 'M11',
            granted: false,
            touchesHealthData: false,
            protected: false,
            outsideCeiling: false,
            letter: 'N',
        },
        {
            key: 'vault.records.read',
            label: { en: 'Read health records', bn: 'স্বাস্থ্য রেকর্ড পড়া' },
            module: 'M07',
            granted: false,
            touchesHealthData: true,
            protected: false,
            outsideCeiling: true,
            letter: 'N',
        },
    ],
    write: { stepUp: true },
    actions: {
        savePermissions: '/admin/roles/r-ops/permissions',
        delete: null,
        history: '/admin/roles/r-ops/history',
        back: '/admin/roles',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/roles/r-ops', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'role permission set, %s',
    (_name, look) => {
        it('has the role name, the ticks and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<RoleShow {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Operations staff' : 'অপারেশনস স্টাফ',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    en
                        ? 'This needs a change to the permission matrix, not a tick'
                        : 'এর জন্য অনুমতির ছক বদলাতে হবে, টিক দিয়ে হবে না',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('link', { name: en ? 'History' : 'ইতিহাস' }),
            ).toHaveAttribute('href', '/admin/roles/r-ops/history');
            await expectNoAxeViolations(container);
        });

        it('the admin role: fixed by the permission matrix', () => {
            applyTheme(look.theme);
            renderKit(
                <RoleShow
                    {...props}
                    role={{
                        ...props.role,
                        code: 'ADM',
                        nameEn: 'Admin',
                        nameBn: 'অ্যাডমিন',
                        isFixed: true,
                    }}
                    actions={{ ...props.actions, savePermissions: null }}
                />,
                { locale: look.locale },
            );

            expect(
                screen.getByText(
                    look.locale === 'en'
                        ? 'Fixed by the permission matrix'
                        : 'অনুমতির ছক অনুযায়ী নির্দিষ্ট',
                ),
            ).toBeInTheDocument();
            expect(screen.queryByRole('button', { name: /Save/ })).toBeNull();
            for (const box of screen.getAllByRole('checkbox')) {
                expect(box).toBeDisabled();
            }
        });
    },
);

describe('role permission set', () => {
    it('saves only the keys to add and to remove, with the version and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<RoleShow {...props} />);
        const save = screen.getByRole('button', { name: 'Save changes' });

        expect(save).toBeDisabled();

        await user.click(
            screen.getByRole('checkbox', { name: 'Manage coverage areas' }),
        );
        await user.click(
            screen.getByRole('checkbox', { name: 'Edit business settings' }),
        );
        await user.click(save);
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Operations stop editing areas',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Save change' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/roles/r-ops/permissions',
            expect.objectContaining({
                method: 'put',
                data: {
                    add: ['settings.edit'],
                    remove: ['admin.areas.manage'],
                    version: 'W/"v1"',
                    reason: 'Operations stop editing areas',
                },
            }),
        );
    });

    it('a no-health role: health keys greyed, never health data', () => {
        renderKit(
            <RoleShow
                {...props}
                role={{ ...props.role, noHealthData: true }}
                permissions={props.permissions.map((row) =>
                    row.touchesHealthData
                        ? { ...row, outsideCeiling: false }
                        : row,
                )}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: 'Read health records' }),
        ).toBeDisabled();
        expect(screen.getAllByText('Never health data').length).toBeGreaterThan(
            0,
        );
    });

    it('deletes a custom unused role with a reason', async () => {
        const user = userEvent.setup();
        renderKit(
            <RoleShow
                {...props}
                role={{
                    ...props.role,
                    id: 'r-ops2',
                    code: 'OPS2',
                    isSystem: false,
                    holderCount: 0,
                }}
                actions={{ ...props.actions, delete: '/admin/roles/r-ops2' }}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Delete role' }));
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Not needed',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Delete role' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/roles/r-ops2',
            expect.objectContaining({
                method: 'delete',
                data: { reason: 'Not needed' },
            }),
        );
    });
});
