// The history of a doctor after a change of the duty roles (browser walk N4): words for both roles, and only what changed.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { doctorPage } from '@/kit/test/fee-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { DoctorHistoryTab } from '@/types/doctors-pages';
import HistoryTab from './tabs/history';

const entry = (supervisor: [boolean, boolean]) => ({
    id: 'a-1',
    occurred_at: '2026-12-22T06:00:00Z',
    action: 'doctor.duty_roles_changed',
    actor: { kind: 'user', label: 'Sample Lead', role: 'ADM' },
    acting_for: null,
    reason: 'Night team',
    changes: [
        { field: 'is_duty_doctor', kind: 'clear', before: false, after: true },
        {
            field: 'is_supervisor',
            kind: 'clear',
            before: supervisor[0],
            after: supervisor[1],
        },
    ],
});
const data = (supervisor: [boolean, boolean]) =>
    ({
        statuses: [],
        reviews: null,
        audit: {
            data: [entry(supervisor)],
            meta: { limit: 20, next_cursor: null, has_more: false },
        },
    }) as unknown as DoctorHistoryTab;

it.each(['en', 'bn'] as const)('names both roles, %s', (locale) => {
    setAdminPage('/admin/doctors/d-1?tab=history');
    const { container } = renderKit(
        <HistoryTab page={doctorPage()} data={data([true, false])} />,
        {
            locale,
        },
    );

    expect(
        screen.getByText(w(locale, 'roster.role.duty_doctor')),
    ).toBeInTheDocument();
    expect(
        screen.getByText(w(locale, 'roster.role.supervisor')),
    ).toBeInTheDocument();
    expect(container.textContent).not.toMatch(/is_duty_doctor|is_supervisor/);
});

it('leaves out the role that stayed as it was', () => {
    setAdminPage('/admin/doctors/d-1?tab=history');
    renderKit(<HistoryTab page={doctorPage()} data={data([false, false])} />);

    expect(
        screen.getByText(w('en', 'roster.role.duty_doctor')),
    ).toBeInTheDocument();
    expect(screen.queryByText(w('en', 'roster.role.supervisor'))).toBeNull();
});
