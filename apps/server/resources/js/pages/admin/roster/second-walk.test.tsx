// AD-14, what the second browser walk found: the day a new shift starts with (N11), the doctor who gives a shift up (N16)
// and the two buttons of the dialog that cancels a shift (N5).
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { published, rosterPage } from '@/kit/doctors/roster-samples';
import { givenUp } from '@/kit/doctors/swap-samples';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import Roster from './index';

beforeEach(() => setPageProps({ auth: { user: { name: 'Planner' } } }));
afterEach(() => vi.useRealTimers());

describe('a new shift', () => {
    it.each([
        ['today, inside the week', '2027-01-13T19:00:00Z', '14/01/2027'],
        ['the Monday of a week to come', '2027-01-05T06:00:00Z', '11/01/2027'],
        [
            'the Monday of a week that is over',
            '2027-01-20T06:00:00Z',
            '11/01/2027',
        ],
    ])('proposes %s', async (_name, now, day) => {
        // Only the date: the pointer and the dialog keep their timers.
        vi.useFakeTimers({ toFake: ['Date'], now: new Date(now) });
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'New shift' }),
        );
        const sheet = within(screen.getByRole('dialog'));

        expect(sheet.getByRole('textbox', { name: /Start date/ })).toHaveValue(
            day,
        );
        expect(sheet.getByRole('textbox', { name: /End date/ })).toHaveValue(
            day,
        );
    });
});

it('does not offer the shift to the doctor who gives it up', async () => {
    renderKit(
        <Roster
            {...rosterPage}
            tab="swap_requests"
            seatChoices={[
                {
                    doctorId: 'd-2',
                    name: 'Dr. Nadia Rahman',
                    roles: ['duty_doctor'],
                },
                {
                    doctorId: 'd-3',
                    name: 'Dr. Rafi Khan',
                    roles: ['duty_doctor'],
                },
            ]}
            swapRequests={[{ ...givenUp, requesterDoctorId: 'd-2' }]}
        />,
    );
    await userEvent.click(
        screen.getByRole('button', {
            name: 'Approve the request of Dr. Nadia Rahman',
        }),
    );
    const offered = within(screen.getByRole('dialog'))
        .getAllByRole('option')
        .map((option) => option.textContent);

    expect(offered).toContain('Dr. Rafi Khan');
    expect(offered).not.toContain('Dr. Nadia Rahman');
});

it.each(['en', 'bn'] as const)(
    'cancels a shift with a word the other button does not share, %s',
    async (locale) => {
        renderKit(<Roster {...rosterPage} shifts={[published]} />, { locale });
        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, 'roster.action.cancel'),
            }),
        );
        const names = within(screen.getByRole('alertdialog'))
            .getAllByRole('button')
            .map((button) => button.textContent?.trim());

        expect(names).toContain(w(locale, 'roster.action.cancel'));
        expect(names).not.toContain(w(locale, 'common.actions.cancel'));
    },
);
