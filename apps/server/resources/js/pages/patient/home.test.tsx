// The first page of a patient after the sign-in (PA-15, WP-26): help in danger first, then what is on now or next, a doctor now or later,
// what waits for the person, and the ways on. A part with nothing to say is not there; a part that could not be read says so.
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
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { HomeConsult, PatientHomePageProps } from '@/types/auth-pages';
import PatientHome from './home';
import { consult, emptyHome, fullHome, waitingHome } from './home-fixtures';

vi.mock('@/kit/queue/live', () => ({
    LiveBooking: ({ bookingId }: { bookingId: string }) => (
        <i data-testid="live">{bookingId}</i>
    ),
}));

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app');
    // The day of the fixtures: a time of another day stands there with its day.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:30:00Z'),
    });
});
afterEach(() => vi.useRealTimers());

const withNext = (one: Partial<HomeConsult>): PatientHomePageProps => ({
    ...emptyHome,
    next: {
        isRead: true,
        data: {
            ...fullHome.next.data!,
            coming: [{ ...consult, ...one }],
            hasMore: false,
            watch: null,
        },
    },
});
const main = () => within(screen.getByRole('main'));

describe.each(looks)('the home of a patient, %s, %s', (locale, theme) => {
    it.each([
        ['empty', emptyHome],
        ['full', fullHome],
        ['waiting', waitingHome],
    ])('%s: one h1 and no axe violation', async (_name, home) => {
        wear(theme);

        const { container } = renderKit(<PatientHome {...home} />, { locale });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Home' : 'হোম',
        );
        await expectNoAxeViolations(container);
    });
});

describe('help in danger', () => {
    it('stands first on the page, with 999 and the way to the help page', () => {
        renderKit(<PatientHome {...fullHome} />);

        const links = main().getAllByRole('link');

        expect(links[0]).toHaveAttribute('href', 'tel:999');
        expect(links[1]).toHaveAttribute('href', '/app/people/p1/emergency');
    });

    it('stands also when every other part could not be read', () => {
        const lost = { isRead: false, data: null };
        renderKit(
            <PatientHome
                picker={null}
                emergencyUrl="/emergency"
                next={lost}
                doctor={lost}
                waits={lost}
                ways={lost}
            />,
        );

        expect(
            main().getByRole('link', { name: 'Emergency help' }),
        ).toHaveAttribute('href', '/emergency');
        expect(
            main().getByText('We cannot show your consults just now.'),
        ).toBeInTheDocument();
        expect(
            main().getByRole('link', { name: 'See all consults' }),
        ).toHaveAttribute('href', '/app/bookings');
        expect(
            main().getByRole('link', { name: 'Book a doctor' }),
        ).toHaveAttribute('href', '/app/book');
    });
});

describe('a new patient', () => {
    it('sees one clear first step and no empty list', () => {
        renderKit(<PatientHome {...emptyHome} />);

        expect(
            main().getByText(/Start here: see a doctor now or book a time/),
        ).toBeInTheDocument();
        expect(
            main().queryByRole('heading', { name: 'Your next consult' }),
        ).toBeNull();
        expect(
            main().queryByRole('heading', { name: 'Waiting for you' }),
        ).toBeNull();
        expect(screen.queryByTestId('live')).toBeNull();
    });
});

describe('what is on now or next', () => {
    it('joins an open call by a plain link, because only that page may use the camera', () => {
        renderKit(<PatientHome {...withNext({ state: 'open' })} />);

        expect(
            main().getByRole('link', { name: /^Join the call/ }),
        ).toHaveAttribute('href', '/app/people/p1/consults/c1/call');
    });

    it.each<[string, Partial<HomeConsult>, RegExp, string | null]>([
        [
            'unpaid',
            { state: 'unpaid', until: '2027-01-15T06:40:00Z', callUrl: null },
            /^Pay by 12:40 pm, or the time goes to somebody else\.$/,
            'Pay now',
        ],
        [
            'checked',
            { state: 'checked', until: '2027-01-15T06:40:00Z', callUrl: null },
            /^We are looking at your payment\. You hear from us by 12:40 pm\.$/,
            null,
        ],
        [
            'coming',
            { state: 'coming', opensAt: '2027-01-15T06:50:00Z', callUrl: null },
            /^You can join the call from 12:50 pm\.$/,
            null,
        ],
        [
            'doctor_out',
            { state: 'doctor_out', callUrl: null },
            /^The doctor cannot come\. See what you can do\.$/,
            null,
        ],
        // Finding 54: at three in the afternoon "by 9:10 am" read as if it were over.
        [
            'unpaid until tomorrow',
            { state: 'unpaid', until: '2027-01-16T03:10:00Z', callUrl: null },
            /^Pay by 16\/01\/2027 9:10 am, or the time goes to somebody else\.$/,
            'Pay now',
        ],
        [
            'checked until tomorrow',
            { state: 'checked', until: '2027-01-15T18:20:00Z', callUrl: null },
            /^We are looking at your payment\. You hear from us by 16\/01\/2027 12:20 am\.$/,
            null,
        ],
    ])('%s: says what is to do', (_state, one, words, action) => {
        renderKit(<PatientHome {...withNext({ needsForm: false, ...one })} />);

        expect(main().getByText(words)).toBeInTheDocument();
        expect(main().queryByRole('link', { name: /^Join/ })).toBeNull();
        if (action !== null) {
            expect(
                main().getByRole('link', { name: new RegExp(`^${action}`) }),
            ).toHaveAttribute('href', consult.url);
        }
    });

    it('says to a helper who may not join why there is no way into the call', () => {
        const closed = 'Your login may not join this call.';
        renderKit(
            <PatientHome
                {...withNext({
                    state: 'coming',
                    callUrl: null,
                    callClosed: closed,
                })}
            />,
        );

        expect(main().getByText(closed)).toBeInTheDocument();
        expect(main().queryByText(/You can join the call/)).toBeNull();
        expect(main().queryByRole('link', { name: /^Join/ })).toBeNull();
    });

    it('names the day: today, tomorrow, or the date', () => {
        const view = renderKit(<PatientHome {...withNext({})} />);
        expect(main().getByText('Today, 1:00 pm')).toBeInTheDocument();

        view.rerender(<PatientHome {...withNext({ day: 'tomorrow' })} />);
        expect(main().getByText('Tomorrow, 1:00 pm')).toBeInTheDocument();

        view.rerender(<PatientHome {...withNext({ day: null })} />);
        expect(
            main().getByText('Friday 15/01/2027, 1:00 pm'),
        ).toBeInTheDocument();
    });

    it('asks for the form only while it is not filled', () => {
        const view = renderKit(
            <PatientHome {...withNext({ needsForm: true })} />,
        );
        expect(
            main().getByRole('link', { name: /^Tell the doctor/ }),
        ).toHaveAttribute('href', consult.url);

        view.rerender(<PatientHome {...withNext({ needsForm: false })} />);
        expect(
            main().queryByRole('link', { name: /^Tell the doctor/ }),
        ).toBeNull();
    });

    it('shows the place in the line, and listens to the live line of that booking', async () => {
        renderKit(<PatientHome {...waitingHome} />);

        expect(main().getByText('You are in the line.')).toBeInTheDocument();
        expect(main().getByText('People before you: 2')).toBeInTheDocument();
        expect(
            main().getByText('About 12 minutes. This can change.'),
        ).toBeInTheDocument();
        expect(
            main().getByRole('link', { name: 'See your place in the line' }),
        ).toHaveAttribute('href', '/app/people/p1/bookings/b9/queue');
        expect(await screen.findByTestId('live')).toHaveTextContent('b9');
    });
});

describe('an answer without the next consults', () => {
    const lost = { isRead: false, data: null };

    it('takes nothing off the page of the same person, and the page listens on', async () => {
        const { rerender } = renderKit(<PatientHome {...waitingHome} />);
        await screen.findByTestId('live');

        rerender(<PatientHome {...waitingHome} next={lost} />);

        expect(screen.getByTestId('live')).toHaveTextContent('b9');
        expect(main().getByText('You are in the line.')).toBeInTheDocument();
        expect(
            main().getByText(
                'This may be a little out of date. We are asking again.',
            ),
        ).toBeInTheDocument();
    });

    it('never leaves the consults of one person on the page of another', () => {
        const { rerender } = renderKit(<PatientHome {...fullHome} />);

        rerender(
            <PatientHome
                {...fullHome}
                picker={{ ...fullHome.picker!, currentId: 'p2' }}
                next={lost}
            />,
        );

        expect(main().queryByText(consult.doctor!)).toBeNull();
    });
});

describe('a doctor', () => {
    it.each<
        [
            NonNullable<
                NonNullable<PatientHomePageProps['doctor']['data']>['now']
            >['state'],
            string | null,
            string,
        ]
    >([
        ['open', null, 'A doctor is here now. You wait about 5 minutes.'],
        [
            'busy',
            null,
            'Many people are waiting now. Look again later, or book a time.',
        ],
        [
            'no_doctor',
            null,
            'No doctor is free just now. Look again in a few minutes, or book a time.',
        ],
        ['closed', null, 'No duty doctor is here now. Book a time instead.'],
        [
            'closed',
            '2027-01-16T03:00:00Z',
            'No duty doctor is here now. The next duty begins on 16/01/2027 9:00 am.',
        ],
    ])('%s, %s: says the truth', (state, opensAt, words) => {
        const { now } = emptyHome.doctor.data!;
        renderKit(
            <PatientHome
                {...emptyHome}
                doctor={{
                    isRead: true,
                    data: {
                        ...emptyHome.doctor.data!,
                        now: {
                            ...now!,
                            state,
                            opensAt,
                            waitMinutes: state === 'open' ? 5 : null,
                        },
                    },
                }}
            />,
        );

        expect(main().getByText(words)).toBeInTheDocument();
        expect(
            main().queryByRole('link', { name: 'See a doctor now' }) !== null,
        ).toBe(state === 'open');
        expect(
            main().getByRole('link', { name: 'Book a doctor' }),
        ).toHaveAttribute('href', '/app/people/p1/book');
    });
});

describe('what waits', () => {
    it('has one row with one link for each, in words', () => {
        renderKit(<PatientHome {...fullHome} />);

        const rows = within(
            main().getByRole('region', { name: 'Waiting for you' }),
        ).getAllByRole('link');

        expect(
            rows.map((row) => [row.textContent, row.getAttribute('href')]),
        ).toEqual([
            ['Still to pay: 1,550৳', '/app/people/p1/dues'],
            [
                'Your question is not with a doctor yet. Still to pay: 200৳',
                '/app/people/p1/doctor-chats/c1/pay',
            ],
            [
                'Your doctor asks you to see another doctor',
                '/app/people/p1/referrals',
            ],
            [
                'Your doctor asked you to come again by 22/01/2027',
                '/app/people/p1/book?doctor=d1',
            ],
            ['Invitations waiting for your answer: 2', '/app/invitations'],
            ['News: আপনার নতুন প্রেসক্রিপশন এসেছে', '/app/notices'],
            ['Your profile is 60% complete. Fill in the rest.', '/app/account'],
        ]);
    });

    it('asks again for the part that could not be read, and for no other', async () => {
        renderKit(
            <PatientHome
                {...emptyHome}
                waits={{ isRead: false, data: fullHome.waits.data }}
            />,
        );

        expect(
            main().getByText('Some of this could not be shown just now.'),
        ).toBeInTheDocument();
        await userEvent.click(
            main().getByRole('button', { name: 'Try again' }),
        );

        expect(reload).toHaveBeenCalledWith({ only: ['waits'] });
    });
});

describe('the ways on', () => {
    it('shows only what the server named, in one order', () => {
        renderKit(<PatientHome {...fullHome} />);

        expect(
            within(main().getByRole('region', { name: 'More' }))
                .getAllByRole('link')
                .map((link) => link.textContent),
        ).toEqual([
            'Health records',
            'Prescriptions',
            'Family',
            'Health videos',
            'Helper',
            'My orders',
            'Support',
        ]);
    });
});

it('asks for the open fee of a question to a doctor, and leads to its payment', () => {
    renderKit(
        <PatientHome
            {...emptyHome}
            waits={{
                isRead: true,
                data: [
                    {
                        key: 'chat_fee',
                        count: null,
                        taka: 200,
                        at: null,
                        title: null,
                        url: '/app/people/p1/doctor-chats/c1/pay',
                    },
                ],
            }}
        />,
    );

    expect(
        main().getByRole('link', {
            name: 'Your question is not with a doctor yet. Still to pay: 200৳',
        }),
    ).toHaveAttribute('href', '/app/people/p1/doctor-chats/c1/pay');
});
