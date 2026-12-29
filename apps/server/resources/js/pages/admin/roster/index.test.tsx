// AD-14 (plan-WP-11 decisions 40 to 42, group E1): the week day by day, what a draft lacks, each
// write with the version and a reason, and the refusals with their times.
import { router, usePage } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { rosterPage } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import Roster from './index';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const URL_NOW = '/admin/roster?week=2027-01-11';

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL_NOW, { permissions: ['doctors.roster.manage'] });
});

/** The card of the shift whose heading holds these words. */
function card(position: number) {
    return within(
        screen
            .getAllByRole('heading', { level: 3 })
            [position].closest('section')!,
    );
}

async function reason(text = 'Because') {
    await userEvent.type(
        screen.getByRole('textbox', { name: /^(Reason|Why)/ }),
        text,
    );
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-14, %s',
    (_name, { locale, theme }) => {
        it('shows the week with an empty day too, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<Roster {...rosterPage} />, {
                locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'roster.title'),
                }),
            ).toBeInTheDocument();
            expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(
                7,
            );
            expect(
                screen.getAllByText(w(locale, 'roster.day.none')),
            ).toHaveLength(4);
            await expectNoAxeViolations(container);
        });
    },
);

describe('AD-14', () => {
    it('shows what a draft lacks and lets nobody publish it like that', () => {
        renderKit(<Roster {...rosterPage} />);
        const empty = card(2);

        expect(empty.getByText('Draft')).toBeInTheDocument();
        expect(empty.getByText('No supervisor')).toBeInTheDocument();
        expect(empty.getByText('No duty doctor')).toBeInTheDocument();
        expect(empty.getByRole('button', { name: 'Publish' })).toBeDisabled();
        expect(card(0).queryByRole('button', { name: 'Publish' })).toBeNull();
        expect(
            card(0).queryByRole('button', { name: 'Delete draft' }),
        ).toBeNull();
    });

    it('publishes with the free times in view, a reason and the version', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(card(1).getByRole('button', { name: 'Publish' }));
        const dialog = within(screen.getByRole('alertdialog'));
        expect(
            dialog.getByText('Dr. Nadia Rahman, free times: 4'),
        ).toBeInTheDocument();
        await reason('Week is ready');
        await userEvent.click(dialog.getByRole('button', { name: 'Publish' }));

        expect(visit.mock.calls[0][0]).toBe(
            '/admin/roster/shifts/s-draft/publish',
        );
        expect(visit.mock.calls[0][1]).toMatchObject({
            method: 'post',
            data: { confirm: true, reason: 'Week is ready', version: 'W/"3"' },
        });
    });

    it('does not say yes to free times the planner did not see', async () => {
        const [, second] = rosterPage.shifts;
        renderKit(
            <Roster
                {...rosterPage}
                shifts={[{ ...second, freeTimesRemoved: [] }]}
            />,
        );
        await userEvent.click(card(0).getByRole('button', { name: 'Publish' }));
        await reason();
        await userEvent.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Publish',
            }),
        );

        expect(visit.mock.calls[0][1]).toMatchObject({
            data: { confirm: false },
        });
    });

    it('sends a new shift as Bangladesh wall clock', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'New shift' }),
        );
        const sheet = within(screen.getByRole('dialog'));
        const day = sheet.getByRole('textbox', { name: /Start date/ });
        await userEvent.clear(day);
        await userEvent.type(day, '17/01/2027');
        await userEvent.type(
            sheet.getByRole('textbox', { name: /Start time/ }),
            '8:00 pm',
        );
        const end = sheet.getByRole('textbox', { name: /End date/ });
        await userEvent.clear(end);
        await userEvent.type(end, '18/01/2027');
        await userEvent.type(
            sheet.getByRole('textbox', { name: /End time/ }),
            '8:00 am',
        );
        await reason('More patients');
        await userEvent.click(sheet.getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0][0]).toBe('/admin/roster/shifts');
        expect(visit.mock.calls[0][1]).toMatchObject({
            method: 'post',
            data: {
                kind: 'instant_gp',
                speciality_id: null,
                starts_at: '2027-01-17 20:00',
                ends_at: '2027-01-18 08:00',
                reason: 'More patients',
            },
        });
    });

    it('opens the times of a shift as they are and sends its version', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(0).getByRole('button', { name: 'Change times' }),
        );
        await reason();
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0][1]).toMatchObject({
            method: 'patch',
            data: {
                starts_at: '2027-01-15 20:00',
                ends_at: '2027-01-16 08:00',
                version: 'W/"7"',
            },
        });
    });

    it('keeps the form and what was typed when the save fails', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(0).getByRole('button', { name: 'Change times' }),
        );
        await reason('More patients');
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        // Every failure ends with this alone.
        act(() => visit.mock.lastCall![1]?.onFinish?.({} as never));

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(
            screen.getByRole('textbox', { name: /^(Reason|Why)/ }),
        ).toHaveValue('More patients');

        act(() => {
            visit.mock.lastCall![1]?.onSuccess?.({} as never);
        });
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('asks which speciality, for a speciality shift only', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(2).getByRole('button', { name: 'Change times' }),
        );
        await reason();
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0][1]).toMatchObject({
            data: { kind: 'speciality', speciality_id: 'sp-1' },
        });
    });

    it('offers for a role only doctors who hold it', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(0).getByRole('button', { name: 'Add a doctor' }),
        );
        const sheet = within(screen.getByRole('dialog'));
        await userEvent.selectOptions(
            sheet.getByRole('combobox', { name: /Role/ }),
            'supervisor',
        );
        expect(
            sheet.queryByRole('option', { name: 'Dr. Nadia Rahman' }),
        ).toBeNull();
        await userEvent.selectOptions(
            sheet.getByRole('combobox', { name: /Doctor/ }),
            'd-4',
        );
        await reason();
        await userEvent.click(
            sheet.getByRole('button', { name: 'Add a doctor' }),
        );

        expect(visit.mock.calls[0][0]).toBe(
            '/admin/roster/shifts/s-night/members',
        );
        expect(visit.mock.calls[0][1]).toMatchObject({
            data: { doctor_id: 'd-4', role: 'supervisor', version: 'W/"7"' },
        });
    });

    it.each([
        ['Cancel shift', 0, 'post', '/admin/roster/shifts/s-night/cancel'],
        ['Delete draft', 1, 'delete', '/admin/roster/shifts/s-draft'],
        [
            'Take off Dr. Nadia Rahman from this shift',
            0,
            'delete',
            '/admin/roster/shifts/s-night/members/m-2',
        ],
    ] as const)(
        'asks for a reason: %s',
        async (name, position, method, url) => {
            renderKit(<Roster {...rosterPage} />);
            await userEvent.click(card(position).getByRole('button', { name }));
            const dialog = within(screen.getByRole('alertdialog'));
            const confirm = dialog.getAllByRole('button').at(-1)!;
            expect(confirm).toBeDisabled();
            await reason();
            await userEvent.click(confirm);

            expect(visit.mock.calls[0][0]).toBe(url);
            expect(visit.mock.calls[0][1]).toMatchObject({
                method,
                data: { reason: 'Because' },
            });
        },
    );

    it('copies the week shown to the next one unless told otherwise', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Copy a week' }),
        );
        await reason();
        await userEvent.click(
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Copy a week',
            }),
        );

        expect(visit.mock.calls[0][0]).toBe('/admin/roster/copy-week');
        expect(visit.mock.calls[0][1]).toMatchObject({
            data: { from: '2027-01-11', to: '2027-01-18', reason: 'Because' },
        });
    });

    it('names who was left out of a copied week, and why', () => {
        renderKit(
            <Roster
                {...rosterPage}
                leftOut={[
                    {
                        doctorName: 'Dr. Nadia Rahman',
                        startsAt: '2027-01-22T20:00:00+06:00',
                        reason: 'slot_clash',
                    },
                ]}
            />,
        );

        expect(
            screen.getByText(
                'Dr. Nadia Rahman, 22/01/2027 8:00 pm: has booked patients then',
            ),
        ).toBeInTheDocument();
    });

    it('tells which times stand in the way of a seat', () => {
        setAdminPage(URL_NOW, {
            errors: { doctor_id: 'This doctor has booked patients.' },
        });
        // The flash of the server is a part of the page object, beside its props.
        Object.assign(usePage(), {
            flash: {
                rosterRefused: {
                    problem: 'slot_clash',
                    doctorName: 'Dr. Nadia Rahman',
                    times: [
                        {
                            startsAt: '2027-01-15T20:30:00+06:00',
                            endsAt: '2027-01-15T21:00:00+06:00',
                        },
                    ],
                    freeTimesRemoved: [],
                },
            },
        });
        renderKit(<Roster {...rosterPage} />);

        const alert = within(screen.getByRole('alert'));
        expect(alert.getByText('Doctor: Dr. Nadia Rahman')).toBeInTheDocument();
        expect(
            alert.getByText('15/01/2027 8:30 pm to 9:00 pm'),
        ).toBeInTheDocument();
    });

    it('closes the form when the refusal is told on the page', async () => {
        renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(0).getByRole('button', { name: 'Change times' }),
        );
        await reason();
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));
        const options = visit.mock.calls[0][1]!;

        act(() => options.onError?.({ ends_at: 'Too long' }));
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        act(() => options.onError?.({ form: 'The shift is over.' }));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('opens the swap requests as an address and shows no week there', async () => {
        const { unmount } = renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            screen.getByRole('tab', { name: 'Swap requests' }),
        );
        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0][0]).toBe(
            '/admin/roster?week=2027-01-11&tab=swap_requests',
        );
        unmount();

        renderKit(<Roster {...rosterPage} tab="swap_requests" />);
        expect(screen.queryByText('Draft')).toBeNull();
    });
});

describe('a page that was open too long', () => {
    it('keeps the open form as it was typed, and adds no box to the toast', async () => {
        const { rerender } = renderKit(<Roster {...rosterPage} />);
        await userEvent.click(
            card(0).getByRole('button', { name: 'Change times' }),
        );
        await reason('Fewer patients');
        await userEvent.click(screen.getByRole('button', { name: 'Save' }));

        const errors = { expired: '' };
        setAdminPage(URL_NOW, { errors });
        act(() => visit.mock.calls[0][1]?.onError?.(errors));
        rerender(<Roster {...rosterPage} />);

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(screen.getByDisplayValue('Fewer patients')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
