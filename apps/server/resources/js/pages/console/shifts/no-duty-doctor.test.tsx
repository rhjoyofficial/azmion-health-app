// DC-18, a shift the reader supervises that has no duty doctor: it is marked until somebody is added,
// and taking the last one off says before the press that nobody is on call then.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SupervisedShift } from '@/types/doctors-pages';
import ConsoleShifts from './index';

const [supervised] = shiftsPage.supervised;
const withSecond: SupervisedShift = {
    ...supervised,
    seats: [
        ...supervised.seats,
        {
            ...supervised.seats[1],
            memberId: 'm-9',
            doctorName: 'Dr. Rafi Khan',
        },
    ],
};
const LAST = /only duty doctor on this shift/;

beforeEach(() => {
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'DC-18, a shift without a duty doctor, %s',
    (_name, { locale, theme }) => {
        it('marks it for the supervisor, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <ConsoleShifts
                    {...shiftsPage}
                    supervised={[
                        { ...supervised, seats: [supervised.seats[0]] },
                    ]}
                />,
                { locale },
            );

            expect(
                screen.getByText(w(locale, 'roster.seats.no_duty_doctor')),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('DC-18, taking a duty doctor off', () => {
    it.each([
        ['the last one', supervised, true],
        ['one of two', withSecond, false],
    ] as const)('says what it means: %s', async (_name, row, isLast) => {
        renderKit(<ConsoleShifts {...shiftsPage} supervised={[row]} />);
        expect(screen.queryByText('No duty doctor')).toBeNull();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Take off Dr. Nadia Rahman from this shift',
            }),
        );

        const words = screen.getByRole('alertdialog');
        expect(within(words).queryAllByText(LAST)).toHaveLength(isLast ? 1 : 0);
        expect(
            within(words).getByRole('button', { name: 'Take off' }),
        ).toBeEnabled();
    });
});
