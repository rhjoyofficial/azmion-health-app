// AD-14: a seat whose doctor cannot work is an empty seat. The page says so at the name and at the
// shift, in words and with a mark, never by colour alone.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { rosterPage } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RosterShift, ShiftSeat } from '@/types/doctors-pages';
import Roster from './index';

const [published, draft] = rosterPage.shifts;
const LAST = /only duty doctor on this shift/;

function broken(
    row: RosterShift,
    role: ShiftSeat['role'],
    cannotWork: ShiftSeat['cannotWork'],
): RosterShift {
    return {
        ...row,
        seats: row.seats.map((seat) =>
            seat.role === role ? { ...seat, cannotWork } : seat,
        ),
    };
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/roster?week=2027-01-11', {
        permissions: ['doctors.roster.manage'],
    });
});

describe('AD-14, a doctor who cannot work', () => {
    it.each([
        ['not_approved', 'Cannot work: not approved now'],
        ['credentials_end', 'Cannot work: registration ends before that'],
        ['login_locked', 'Cannot work: sign-in is locked'],
    ] as const)('says why at the name, %s', (why, words) => {
        renderKit(
            <Roster
                {...rosterPage}
                shifts={[broken(published, 'duty_doctor', why)]}
            />,
        );
        const seat = screen.getByText('Dr. Nadia Rahman').closest('li');
        const mark = within(seat as HTMLElement).getByText(words);

        expect(mark.querySelector('svg')).not.toBeNull();
        expect(
            screen.getByText('No duty doctor').querySelector('svg'),
        ).not.toBeNull();
        expect(screen.queryByText('No supervisor')).toBeNull();
    });

    it('counts the supervisor the same way', () => {
        renderKit(
            <Roster
                {...rosterPage}
                shifts={[broken(published, 'supervisor', 'not_approved')]}
            />,
        );

        expect(screen.getByText('No supervisor')).toBeInTheDocument();
        expect(screen.queryByText('No duty doctor')).toBeNull();
    });

    it('is enough when another duty doctor can work, and that one is the last then', async () => {
        const row = broken(published, 'duty_doctor', 'not_approved');
        renderKit(
            <Roster
                {...rosterPage}
                shifts={[
                    {
                        ...row,
                        seats: [
                            ...row.seats,
                            {
                                ...published.seats[1],
                                memberId: 'm-9',
                                doctorName: 'Dr. Rafi Khan',
                            },
                        ],
                    },
                ]}
            />,
        );
        expect(screen.queryByText('No duty doctor')).toBeNull();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Take off Dr. Rafi Khan from this shift',
            }),
        );

        expect(screen.getByRole('alertdialog')).toHaveAccessibleDescription(
            LAST,
        );
    });

    it('cannot be published with nobody who can work', () => {
        renderKit(
            <Roster
                {...rosterPage}
                shifts={[broken(draft, 'duty_doctor', 'not_approved')]}
            />,
        );

        expect(screen.getByRole('button', { name: 'Publish' })).toBeDisabled();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'is axe clean, %s',
        async (_name, { locale, theme }) => {
            applyTheme(theme);
            const { container } = renderKit(
                <Roster
                    {...rosterPage}
                    shifts={[broken(published, 'duty_doctor', 'not_approved')]}
                />,
                { locale },
            );
            await expectNoAxeViolations(container);
        },
    );
});
