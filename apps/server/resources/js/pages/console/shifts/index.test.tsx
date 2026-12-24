// DC-18 (plan-WP-11 decisions 42 and 43, group E1): the own shifts with one name, the switch, and
// for a supervisor the duty doctors of the shift. The Night and Bangla looks, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ConsoleShifts from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'DC-18, %s',
    (_name, { locale, theme }) => {
        it('shows shifts, times and the switch, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<ConsoleShifts {...shiftsPage} />, {
                locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'roster.my.title'),
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('radio', {
                    name: w(locale, 'roster.duty.available'),
                }),
            ).toBeChecked();
            expect(
                screen.getAllByText(new RegExp('16/01/2027')).length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        });
    },
);

describe('DC-18', () => {
    it('names the supervisor of a shift and the reader nowhere as one', () => {
        renderKit(<ConsoleShifts {...shiftsPage} />);

        expect(
            screen.getByText('Supervisor: Dr. Salma Begum'),
        ).toBeInTheDocument();
        expect(screen.getAllByText(/^Supervisor: /)).toHaveLength(1);
    });

    it('sends a doctor whose consent is old to the text', () => {
        renderKit(
            <ConsoleShifts
                {...shiftsPage}
                consentDueUrl="/console/consent/doctor"
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Read and agree' }),
        ).toHaveAttribute('href', '/console/consent/doctor');
    });

    it('says when the week is empty and leaves the supervisor part out', () => {
        renderKit(
            <ConsoleShifts {...shiftsPage} shifts={[]} supervised={[]} />,
        );

        expect(
            screen.getByText('You have no shift this week'),
        ).toBeInTheDocument();
        expect(screen.queryByText('Shifts you supervise')).toBeNull();
    });

    it('adds a duty doctor with the version of the shift and nothing else', async () => {
        renderKit(<ConsoleShifts {...shiftsPage} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Add a doctor' }),
        );
        const sheet = screen.getByRole('dialog');
        const send = within(sheet).getByRole('button', {
            name: 'Add a doctor',
        });
        expect(send).toBeDisabled();
        await userEvent.selectOptions(
            within(sheet).getByRole('combobox'),
            'd-3',
        );
        await userEvent.click(send);

        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/console/shifts/s-night/members',
            { doctor_id: 'd-3', role: 'duty_doctor', version: 'W/"7"' },
        ]);
    });

    it('takes a duty doctor off after one question; the own seat has no way off', async () => {
        renderKit(<ConsoleShifts {...shiftsPage} />);
        expect(
            screen.queryByRole('button', {
                name: 'Take off Dr. Karim Uddin from this shift',
            }),
        ).toBeNull();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Take off Dr. Nadia Rahman from this shift',
            }),
        );
        await userEvent.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Take off',
            }),
        );

        expect(visit.mock.calls[0][0]).toBe(
            '/console/shifts/s-night/members/m-2',
        );
        expect(visit.mock.calls[0][1]).toMatchObject({
            method: 'delete',
            data: { version: 'W/"7"' },
        });
    });

    it('shows what the server refused', () => {
        setPageProps({
            auth: { user: { name: 'Dr. Karim Uddin' } },
            errors: { doctor_id: 'This doctor has another shift.' },
        });
        renderKit(<ConsoleShifts {...shiftsPage} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This doctor has another shift.',
        );
    });
});
