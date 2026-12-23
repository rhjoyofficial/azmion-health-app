// AD-12, the tab "schedule": the same editor with a reason, in both languages.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { fullPlan } from '@/kit/schedule/test-fixtures';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import ScheduleTab from './schedule';

it.each(['en', 'bn'] as const)(
    'shows the plan of the doctor, %s',
    async (locale) => {
        setAdminPage('/admin/doctors/d1', {
            permissions: ['doctors.schedules.edit_any'],
        });
        const { container } = renderKit(
            <ScheduleTab
                data={{
                    plan: fullPlan(),
                    actions: {
                        save: '/admin/doctors/d1/schedule',
                        addException: '/admin/doctors/d1/schedule/exceptions',
                    },
                }}
                page={{} as DoctorShowPageProps}
            />,
            { locale },
        );

        expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(7);
        expect(container.textContent).not.toMatch(/schedule\.[a-z]/);
        await expectNoAxeViolations(container);
    },
);
