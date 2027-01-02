// The doctor's own bookings of a day (plan-WP-12 decision 6, group D): four looks axe clean, the words of
// each card, and the way to another day.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ConsoleBookings from './index';
import { baby, doctorDay, helped, passed, visit } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        { auth: { user: { name: 'Dr. Karim Uddin' } } },
        '/console/bookings?day=2027-01-17',
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the day of a doctor, %s',
    (_name, { locale, theme }) => {
        it('shows the patients, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(
                <ConsoleBookings {...doctorDay([visit, baby])} />,
                { locale },
            );

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: w(locale, 'booking_office.own.title'),
                }),
            ).toBeInTheDocument();
            expect(screen.getAllByRole('article')).toHaveLength(2);
            await expectNoAxeViolations(container);
        });
    },
);

describe('the day of a doctor', () => {
    it('says who, how old, and what was sent, also when little is known', () => {
        renderKit(<ConsoleBookings {...doctorDay([visit, baby])} />);

        expect(screen.getByText('62 years, Female')).toBeInTheDocument();
        expect(screen.getByText('Has written to you')).toBeInTheDocument();
        expect(screen.getByText('Has a recording for you')).toBeInTheDocument();
        expect(screen.getByText('Under one year')).toBeInTheDocument();
        expect(screen.getByText('Patient without a name')).toBeInTheDocument();
        expect(screen.getByText('Has sent nothing yet')).toBeInTheDocument();
    });

    it('says that a patient has not agreed yet, and when the doctor may ask aloud', () => {
        const { rerender } = renderKit(
            <ConsoleBookings {...doctorDay([passed])} />,
        );
        const aloud = w('en', 'booking_office.own.waits_ask');
        expect(
            screen.getByText(w('en', 'booking_office.own.waits_body')),
        ).toBeVisible();
        expect(screen.queryByText(aloud)).toBeNull();

        rerender(<ConsoleBookings {...doctorDay([helped])} />);
        expect(screen.getByText(aloud)).toBeVisible();
    });

    it('says why a doctor who is not approved now sees nobody, and offers no day', () => {
        renderKit(
            <ConsoleBookings
                {...doctorDay([])}
                isApproved={false}
                officePhone="09610-000000"
            />,
        );

        expect(
            screen.getByText(w('en', 'booking_office.own.closed.title')),
        ).toBeInTheDocument();
        expect(
            screen.getByText(/If you think this is a mistake, call our office/),
        ).toHaveTextContent('09610-000000');
        expect(screen.queryByText('No patients on this day')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Day before' })).toBeNull();
    });

    it.each([
        ['2026-01-01', 0],
        ['2099-01-01', 1],
    ])(
        'promises patients only for a day that can still fill, %s',
        (day, lines) => {
            renderKit(<ConsoleBookings {...doctorDay([])} day={day} />);

            expect(screen.getByText('No patients on this day')).toBeVisible();
            expect(
                screen.queryAllByText(
                    w('en', 'booking_office.own.empty.message'),
                ),
            ).toHaveLength(lines);
            expect(
                screen.queryByText(w('en', 'common.state.empty.message')),
            ).toBeNull();
        },
    );

    it('goes to the day before', async () => {
        renderKit(<ConsoleBookings {...doctorDay([])} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Day before' }),
        );

        expect(screen.getByText('No patients on this day')).toBeInTheDocument();
        expect(get.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/bookings',
            { day: '2027-01-16' },
        ]);
    });

    it('goes two days back for two quick presses', async () => {
        renderKit(<ConsoleBookings {...doctorDay([])} />);
        const before = screen.getByRole('button', { name: 'Day before' });

        await userEvent.click(before);
        await userEvent.click(before);

        expect(get.mock.lastCall?.[1]).toEqual({ day: '2027-01-15' });
    });

    it('keeps the day when it asks for more', async () => {
        renderKit(
            <ConsoleBookings
                {...doctorDay([visit], '/console/bookings?day=x&cursor=c2')}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'data.pagination.load_more'),
            }),
        );

        expect(get.mock.lastCall?.[1]).toEqual({
            day: '2027-01-17',
            cursor: 'c2',
        });
    });
});
