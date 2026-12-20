// PermissionMatrix (AD-07, plan-WP-09 decisions 29 to 31, 55): one tick per key, grouped by module;
// protected keys, keys outside the role's ceiling and health keys of a no-health role are shown
// and never enabled, each with its reason. Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RolePermissionRow } from '@/types/admin-pages';
import { PermissionMatrix } from './permission-matrix';

const rows: RolePermissionRow[] = [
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
        key: 'vault.records.read',
        label: { en: 'Read health records', bn: 'স্বাস্থ্য রেকর্ড পড়া' },
        module: 'M07',
        granted: false,
        touchesHealthData: true,
        protected: false,
        outsideCeiling: true,
        letter: 'N',
    },
];

function checkedOf(list: RolePermissionRow[]) {
    return new Set(list.filter((row) => row.granted).map((row) => row.key));
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'permission matrix, %s',
    (_name, look) => {
        it('groups by module, shows each reason and has no axe violation', async () => {
            setAdminPage('/admin/roles/r-ops');
            applyTheme(look.theme);
            const { container } = renderKit(
                <PermissionMatrix
                    label="Operations staff"
                    permissions={rows}
                    checked={checkedOf(rows)}
                    onChange={() => undefined}
                />,
                { locale: look.locale },
            );
            const en = look.locale === 'en';

            expect(
                screen.getByRole('checkbox', {
                    name: en ? 'Manage coverage areas' : 'সেবার এলাকা পরিচালনা',
                }),
            ).toBeChecked();
            expect(
                screen.getByRole('checkbox', {
                    name: en ? 'Read health records' : 'স্বাস্থ্য রেকর্ড পড়া',
                }),
            ).toBeDisabled();
            expect(
                screen.getByRole('checkbox', {
                    name: en
                        ? 'See own menus and permissions'
                        : 'নিজের মেনু ও অনুমতি দেখা',
                }),
            ).toBeDisabled();
            expect(
                screen.getByText(
                    en
                        ? 'This needs a change to the permission matrix, not a tick'
                        : 'এর জন্য অনুমতির ছক বদলাতে হবে, টিক দিয়ে হবে না',
                ),
            ).toBeInTheDocument();
            expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(
                3,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('permission matrix', () => {
    it('reports a tick and an untick', async () => {
        setAdminPage('/admin/roles/r-ops');
        const change = vi.fn();
        const user = userEvent.setup();
        renderKit(
            <PermissionMatrix
                label="Operations staff"
                permissions={rows}
                checked={checkedOf(rows)}
                onChange={change}
            />,
        );

        await user.click(
            screen.getByRole('checkbox', { name: 'Manage coverage areas' }),
        );

        expect(change).toHaveBeenCalledWith('admin.areas.manage', false);
    });

    it('greys every health key of a no-health role', () => {
        setAdminPage('/admin/roles/r-ce');
        const health = { ...rows[2]!, outsideCeiling: false };
        renderKit(
            <PermissionMatrix
                label="Content editor"
                permissions={[health]}
                checked={new Set()}
                onChange={() => undefined}
                noHealthData
            />,
            { locale: 'bn' },
        );

        expect(
            screen.getByRole('checkbox', { name: 'স্বাস্থ্য রেকর্ড পড়া' }),
        ).toBeDisabled();
        expect(screen.getByText('কখনো স্বাস্থ্য তথ্য নয়')).toBeInTheDocument();
    });

    it('read only: every tick disabled', () => {
        setAdminPage('/admin/roles/r-adm');
        renderKit(
            <PermissionMatrix
                label="Admin"
                permissions={rows}
                checked={checkedOf(rows)}
                onChange={() => undefined}
                readOnly
            />,
        );

        for (const box of screen.getAllByRole('checkbox')) {
            expect(box).toBeDisabled();
        }
    });
});
