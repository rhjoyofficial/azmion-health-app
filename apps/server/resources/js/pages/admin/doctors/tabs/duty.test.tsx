// AD-12, tab "duty" (plan-WP-11 decision 57, group E1).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { night } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorDutyTab, DoctorShowPageProps } from '@/types/doctors-pages';
import DutyTab from './duty';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const page = {} as DoctorShowPageProps;
const data: DoctorDutyTab = {
    roles: ['DUT'],
    rolesVersion: 'v1',
    shifts: [{ shift: night, role: 'duty_doctor' }],
    saveRoles: { url: '/admin/doctors/d-1/duty-roles', stepUp: true },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1?tab=duty');
});

describe('AD-12 duty', () => {
    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'is axe clean, %s',
        async (_name, { locale, theme }) => {
            applyTheme(theme);
            const { container } = renderKit(
                <DutyTab data={data} page={page} />,
                { locale },
            );

            expect(
                screen.getByText(new RegExp('15/01/2027')),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        },
    );

    it('saves the whole set with its version and a reason', async () => {
        renderKit(<DutyTab data={data} page={page} />);
        const save = screen.getByRole('button', { name: 'Save roles' });
        expect(save).toBeDisabled();
        await userEvent.click(
            screen.getByRole('checkbox', { name: /Supervisor/ }),
        );
        await userEvent.click(save);
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(dialog.getByRole('textbox'), 'Leads the night');
        await userEvent.click(
            dialog.getByRole('button', { name: 'Save roles' }),
        );

        expect(visit.mock.calls[0][0]).toBe('/admin/doctors/d-1/duty-roles');
        expect(visit.mock.calls[0][1]).toMatchObject({
            method: 'put',
            data: {
                roles: ['DUT', 'SUP'],
                expected: 'v1',
                reason: 'Leads the night',
            },
        });
    });

    it('shows the roles only to a reader who may not change them', () => {
        renderKit(
            <DutyTab
                data={{ ...data, saveRoles: null, shifts: [] }}
                page={page}
            />,
        );

        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.getByText('Duty doctor')).toBeInTheDocument();
        expect(screen.getByText('No shift to come')).toBeInTheDocument();
    });
});
