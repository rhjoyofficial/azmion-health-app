// AD-12, tab "duty": the shifts to come of a doctor who cannot work, and what each of them lacks now.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { heart, night } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorDutyTab, DoctorShowPageProps } from '@/types/doctors-pages';
import DutyTab from './duty';

const page = {} as DoctorShowPageProps;
const data: DoctorDutyTab = {
    roles: ['DUT'],
    rolesVersion: 'v1',
    shifts: [
        {
            shift: heart,
            role: 'duty_doctor',
            cannotWork: 'not_approved',
            lacks: [],
        },
        {
            shift: night,
            role: 'duty_doctor',
            cannotWork: 'not_approved',
            lacks: ['duty_doctor'],
        },
    ],
    saveRoles: null,
};

beforeEach(() => setAdminPage('/admin/doctors/d-1?tab=duty'));

describe('AD-12 duty, a doctor who cannot work', () => {
    it('says it on every shift, and on the one that has nobody now what it lacks', () => {
        renderKit(<DutyTab data={data} page={page} />);
        const [covered, empty] = screen.getAllByRole('listitem');

        for (const row of [covered, empty]) {
            expect(
                within(row)
                    .getByText('Cannot work: not approved now')
                    .querySelector('svg'),
            ).not.toBeNull();
        }

        expect(within(covered).queryByText('No duty doctor')).toBeNull();
        expect(
            within(empty).getByText('No duty doctor').querySelector('svg'),
        ).not.toBeNull();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'is axe clean, %s',
        async (_name, { locale, theme }) => {
            applyTheme(theme);
            const { container } = renderKit(
                <DutyTab data={data} page={page} />,
                { locale },
            );
            await expectNoAxeViolations(container);
        },
    );
});
