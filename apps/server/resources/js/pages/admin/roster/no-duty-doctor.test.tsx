// AD-14, a published shift without a duty doctor: the last one can be taken off (somebody ill must be
// able to go), the question says before the press what that means, and the shift is marked until
// somebody is added. And a refusal about a doctor is told on the page when the open form has no field
// for a doctor.
import { router, usePage } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { rosterPage } from '@/kit/doctors/roster-samples';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { RosterShift } from '@/types/doctors-pages';
import Roster from './index';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const [published, draft] = rosterPage.shifts;
const LAST = /only duty doctor on this shift/;

function without(row: RosterShift): RosterShift {
    return {
        ...row,
        seats: row.seats.filter((seat) => seat.role === 'supervisor'),
    };
}

function withSecond(row: RosterShift): RosterShift {
    return {
        ...row,
        seats: [
            ...row.seats,
            { ...row.seats[1], memberId: 'm-9', doctorName: 'Dr. Rafi Khan' },
        ],
    };
}

function takeOff() {
    return userEvent.click(
        screen.getByRole('button', {
            name: 'Take off Dr. Nadia Rahman from this shift',
        }),
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/roster?week=2027-01-11', {
        permissions: ['doctors.roster.manage'],
    });
});

describe('AD-14, a shift without a duty doctor', () => {
    it('says before the last one of a published shift is taken off that nobody is on call then', async () => {
        renderKit(<Roster {...rosterPage} shifts={[published]} />);
        await takeOff();

        expect(screen.getByRole('alertdialog')).toHaveAccessibleDescription(
            LAST,
        );
    });

    it.each([
        ['another duty doctor stays', withSecond(published)],
        ['the shift is a draft', draft],
    ] as const)('does not say it when %s', async (_name, row) => {
        renderKit(<Roster {...rosterPage} shifts={[row]} />);
        await takeOff();

        expect(screen.getByRole('alertdialog')).not.toHaveAccessibleDescription(
            LAST,
        );
    });

    it('marks the published shift until somebody is added', () => {
        const { unmount } = renderKit(
            <Roster {...rosterPage} shifts={[without(published)]} />,
        );
        expect(screen.getByText('No duty doctor')).toBeInTheDocument();
        unmount();
        renderKit(<Roster {...rosterPage} shifts={[published]} />);
        expect(screen.queryByText('No duty doctor')).toBeNull();
    });

    it('tells on the page which doctor stands in the way of a changed shift', async () => {
        const { rerender } = renderKit(
            <Roster {...rosterPage} shifts={[published]} />,
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Change times' }),
        );
        await userEvent.type(
            screen.getByRole('textbox', { name: /^Why/ }),
            'Other work',
        );
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));
        const errors = { doctor_id: 'This doctor cannot do it.' };
        Object.assign(usePage().props, { errors });
        act(() => visit.mock.calls[0][1]!.onError!(errors));
        rerender(<Roster {...rosterPage} shifts={[published]} />);

        expect(screen.queryByRole('dialog')).toBeNull();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This doctor cannot do it.',
        );
    });
});
