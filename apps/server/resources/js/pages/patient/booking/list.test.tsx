// My consults (group B): the state in words, the minutes that are left to pay, and the two tabs as addresses.
import { router } from '@inertiajs/react';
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
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import BookingList from './list';
import { list } from './mine-fixtures';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const nothing = {
    ...list,
    bookings: { ...list.bookings, data: [] },
};

useLooks();

afterEach(() => vi.useRealTimers());
beforeEach(() => {
    // The day of the samples: a time alone is a time of today.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:00:00Z'),
    });
    vi.clearAllMocks();
    signedIn({}, '/app/people/p1/bookings');
});

describe.each(looks)('my consults, %s, %s', (locale, theme) => {
    it.each([
        ['with rows', list],
        ['empty', nothing],
    ])('has no axe violation: %s', async (_name, props) => {
        wear(theme);
        const { container } = renderKit(<BookingList {...props} />, { locale });

        await expectNoAxeViolations(container);
    });
});

it('says the state in words, and until when to pay', () => {
    renderKit(<BookingList {...list} />);
    const rows = within(
        screen.getByRole('list', { name: 'My consults' }),
    ).getAllByRole('listitem');

    expect(rows).toHaveLength(2);
    expect(rows[0]).toHaveTextContent('Confirmed');
    expect(
        within(rows[0]!).getByRole('link', { name: 'See this consult' }),
    ).toHaveAccessibleDescription(/Sunday 17\/01\/2027/);
    expect(rows[1]).toHaveTextContent('Waiting for payment');
    expect(rows[1]).toHaveTextContent(/Pay before 12:10/);
    expect(
        within(rows[1]!).getByRole('link', { name: 'Go on and pay' }),
    ).toHaveAttribute('href', '/app/people/p1/bookings/b2');
});

it('sends nobody to pay again while money for it is looked at', () => {
    const [first, second] = list.bookings.data;
    renderKit(
        <BookingList
            {...list}
            bookings={{
                ...list.bookings,
                data: [
                    first!,
                    {
                        ...second!,
                        own: {
                            ...second!.own!,
                            payBy: null,
                            checkedUntil: '2027-01-16T06:00:00Z',
                        },
                    },
                ],
            }}
        />,
    );
    const row = within(
        screen.getByRole('list', { name: 'My consults' }),
    ).getAllByRole('listitem')[1]!;

    expect(row).toHaveTextContent(/by 16\/01\/2027 12:00/);
    expect(row).not.toHaveTextContent(/Pay before/);
    expect(within(row).getByRole('link')).toHaveAccessibleName(
        'See this consult',
    );
});

it('does not call a consult confirmed whose time is over', () => {
    renderKit(<BookingList {...list} tab="past" />);

    expect(screen.getByText('The time is over')).toBeVisible();
    expect(screen.queryByText('Confirmed')).not.toBeInTheDocument();
});

it('opens the other tab by its address', async () => {
    const user = userEvent.setup();
    renderKit(<BookingList {...list} />);
    await user.click(screen.getByRole('tab', { name: 'Past' }));

    expect(get.mock.calls[0]?.slice(0, 2)).toEqual([
        '/app/people/p1/bookings',
        { tab: 'past' },
    ]);
});

it.each(['bn', 'en'] as const)(
    'says to a reader too that a call did not take place, not that it was cancelled, in %s',
    (locale) => {
        const row = list.bookings.data[0]!;
        renderKit(
            <BookingList
                {...list}
                tab="past"
                bookings={{
                    ...list.bookings,
                    data: [
                        {
                            ...row,
                            booking: { ...row.booking, status: 'cancelled' },
                            callNotHeld: true,
                            own: undefined,
                        },
                    ],
                }}
            />,
            { locale },
        );

        expect(
            screen.getByText(w(locale, 'booking_mine.not_held.state')),
        ).toBeVisible();
        expect(
            screen.queryByText(w(locale, 'booking.status.cancelled')),
        ).toBeNull();
    },
);

it('offers no booking to somebody who only reads', () => {
    renderKit(<BookingList {...nothing} bookUrl={null} />);

    expect(screen.getByText('No consult is coming')).toBeVisible();
    expect(
        screen.queryByRole('link', { name: 'Book a consult' }),
    ).not.toBeInTheDocument();
    expect(screen.queryByText(/Book a time/)).not.toBeInTheDocument();
});

it('says when the doctor of a coming consult cannot come', () => {
    renderKit(
        <BookingList
            {...list}
            bookings={{
                ...list.bookings,
                data: [{ ...list.bookings.data[0]!, doctorCannotCome: true }],
            }}
        />,
    );

    expect(
        screen.getByText('Your doctor cannot come at this time'),
    ).toBeVisible();
});

it('says that a doctor waits for an answer, and keeps a plain way once none does', () => {
    const url = '/app/people/p1/referrals';
    const { rerender } = renderKit(
        <BookingList {...list} referrals={{ waiting: 1, url }} />,
    );
    expect(screen.getByText('A doctor waits for your answer')).toBeVisible();
    expect(
        screen.getByRole('link', { name: 'Another doctor' }),
    ).toHaveAttribute('href', url);

    rerender(<BookingList {...list} referrals={{ waiting: 0, url }} />);
    expect(screen.queryByText('A doctor waits for your answer')).toBeNull();
    expect(screen.getByRole('link', { name: 'Another doctor' })).toBeVisible();
});
