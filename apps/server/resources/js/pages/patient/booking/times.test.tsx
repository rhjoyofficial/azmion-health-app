// PA-26: one doctor, one day, one time, one price. What is sent is what was shown, once; a time that is
// gone, a price that changed and a dead line are told in words, and nothing says "booked" by itself.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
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
import type { BookingTimesPage } from '@/types/booking-pages';
import BookingTimes from './times';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const HERE = '/app/people/p1/book/doctors/d1';
const page: BookingTimesPage = {
    barName: null,
    doctor: {
        id: 'd1',
        name: 'Sadia Islam',
        title: 'Dr.',
        photoUrl: null,
        photoSmallUrl: null,
        specialities: ['Medicine'],
        qualificationLine: 'MBBS',
        bmdcNumber: 'A-1',
        languages: ['bn'],
        feeFromTaka: 400,
        nextFreeAt: '2027-01-16T10:00:00Z',
        isSample: true,
    },
    day: '2027-01-16',
    days: [
        { day: '2027-01-16', free: 2 },
        { day: '2027-01-17', free: 1 },
    ],
    times: [
        {
            id: 't1',
            startsAt: '2027-01-16T10:00:00Z',
            endsAt: '2027-01-16T10:15:00Z',
            modes: ['video', 'audio'],
            prices: { video: 500, audio: 400 },
        },
        {
            id: 't2',
            startsAt: '2027-01-16T10:30:00Z',
            endsAt: '2027-01-16T10:45:00Z',
            modes: ['audio'],
            prices: { video: null, audio: 700 },
        },
    ],
    holdMinutes: 10,
    bookUrl: '/app/people/p1/bookings',
    dangerCheckId: 'c1',
    ownDoctor: null,
    referral: null,
    bookingsUrl: '/app/people/p2/bookings',
    startUrl: '/app/people/p1/book',
    doctorsUrl: '/app/people/p1/book/doctors',
    emergencyUrl: '/app/people/p1/emergency',
};
const t = (key: string, values = {}) => w('en', `booking_find.${key}`, values);
const view = (over: Partial<BookingTimesPage> = {}) => (
    <BookingTimes {...page} {...over} />
);
const book = () => screen.getByRole('button', { name: t('times.book') });
const pick = (time: string) =>
    userEvent.click(screen.getByRole('button', { name: time }));

useLooks();

beforeEach(() => {
    post.mockReset();
    get.mockReset();
    signedIn({}, HERE);
    window.history.replaceState({}, '', HERE);
});

describe('choosing', () => {
    it('keeps the button shut until a time and a type are chosen, then sends exactly what was shown, once', async () => {
        renderKit(view());
        expect(book()).toBeDisabled();
        await pick('4:00 pm');
        expect(book()).toBeDisabled();
        await userEvent.click(
            screen.getByRole('radio', { name: /Audio, 400৳/ }),
        );
        await userEvent.dblClick(book());

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            page.bookUrl,
            {
                slot_id: 't1',
                mode: 'audio',
                fee_shown_taka: 400,
                danger_check_id: 'c1',
            },
        ]);
    });

    it('takes the only type of a time and the price of that time, never of the one before', async () => {
        renderKit(view());
        await pick('4:00 pm');
        await userEvent.click(
            screen.getByRole('radio', { name: /Video, 500৳/ }),
        );
        await pick('4:30 pm');
        await userEvent.click(book());

        expect(post.mock.calls[0][1]).toMatchObject({
            slot_id: 't2',
            mode: 'audio',
            fee_shown_taka: 700,
        });
    });

    it('asks for another day without sending the whole page again and forgets the time', async () => {
        renderKit(view());
        await pick('4:30 pm');
        await userEvent.click(screen.getByRole('button', { name: /Sun 17/ }));

        const [url, data, options] = get.mock.calls[0];
        expect([url, data]).toEqual([HERE, { day: '2027-01-17' }]);
        expect(options?.only).toEqual(
            expect.arrayContaining(['day', 'days', 'times', 'bookUrl']),
        );
        act(() => {
            options?.onSuccess?.({ props: {} } as never);
            options?.onFinish?.({} as never);
        });
        expect(book()).toBeDisabled();
    });

    it('says how long the time is kept', () => {
        renderKit(view());

        expect(screen.getByText(t('times.hold', { n: 10 }))).toBeVisible();
    });
});

describe('what the server refuses', () => {
    it('drops a time that is gone and says so at the times', async () => {
        const { rerender } = renderKit(view());
        await pick('4:30 pm');
        signedIn({ errors: { slot: 'This time is no longer free.' } }, HERE);
        rerender(view({ times: [page.times[0]] }));

        expect(screen.getByText('This time is no longer free.')).toBeVisible();
        expect(book()).toBeDisabled();
    });

    it('shows the new price and sends it only when it is pressed again', async () => {
        const { rerender } = renderKit(view());
        await pick('4:30 pm');
        signedIn({ errors: { fee: 'The price has changed.' } }, HERE);
        rerender(
            view({
                times: [
                    {
                        ...page.times[1],
                        prices: { video: null, audio: 900 },
                    },
                ],
            }),
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The price has changed.',
        );
        expect(post).not.toHaveBeenCalled();
        await userEvent.click(book());
        expect(post.mock.calls[0][1]).toMatchObject({ fee_shown_taka: 900 });
    });

    it.each(['dangerCheck', 'area', 'form'])(
        'leads to the first page after %s',
        (field) => {
            signedIn({ errors: { [field]: 'Not yet.' } }, HERE);
            renderKit(view({ bookUrl: null }));

            expect(screen.getByRole('alert')).toHaveTextContent('Not yet.');
            expect(
                screen.getByRole('link', { name: t('times.to_start') }),
            ).toHaveAttribute('href', page.startUrl);
        },
    );

    it('says that this doctor is on the own side, offers no time and leads to the other doctors', async () => {
        const words = 'You cannot book a time with yourself.';
        const { container } = renderKit(
            view({
                ownDoctor: words,
                bookUrl: null,
                times: [],
                days: [{ day: '2027-01-16', free: 0 }],
            }),
        );

        expect(screen.getByText(words)).toBeVisible();
        expect(screen.queryByText(t('times.not_yet_title'))).toBeNull();
        expect(
            screen.queryByRole('button', { name: t('times.book') }),
        ).toBeNull();
        expect(screen.queryByRole('radio')).toBeNull();
        expect(
            screen.getByRole('link', { name: t('times.to_doctors') }),
        ).toHaveAttribute('href', page.doctorsUrl);
        await expectNoAxeViolations(container);
    });

    it('leads to the consults when too many of them are unpaid, not to the first page', () => {
        signedIn({ errors: { unpaid: 'Too many unpaid bookings.' } }, HERE);
        renderKit(view());

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Too many unpaid bookings.',
        );
        expect(
            within(screen.getByRole('alert')).getByRole('link', {
                name: w('en', 'booking_mine.list.title'),
            }),
        ).toHaveAttribute('href', page.bookingsUrl);
        expect(
            screen.queryByRole('link', { name: t('times.to_start') }),
        ).toBeNull();
    });

    it('has no button to book while a step is open, and says where it is', () => {
        renderKit(view({ bookUrl: null, dangerCheckId: null }));

        expect(
            screen.queryByRole('button', { name: t('times.book') }),
        ).toBeNull();
        expect(screen.getByText(t('times.not_yet_title'))).toBeVisible();
    });

    it('never says that nothing happened when the line died: the time may be kept', async () => {
        renderKit(view());
        await pick('4:30 pm');
        await userEvent.click(book());
        const options = post.mock.calls[0][2] as VisitOptions;
        act(() => {
            expect(options.onNetworkError?.(new Error('down'))).toBe(false);
            options.onFinish?.({} as never);
        });

        expect(screen.getByRole('alert')).toHaveTextContent(
            t('times.failed_line'),
        );
        expect(
            screen.getByText(t('times.failed_line')).closest('[data-tone]'),
        ).toHaveAttribute('data-tone', 'warning');
        expect(book()).toBeEnabled();
    });
});

it.each(looks)('has no accessibility fault in %s %s', async (locale, theme) => {
    wear(theme);
    const { container } = renderKit(view(), { locale });

    await expectNoAxeViolations(container);
});

describe('the window that says the session ends', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it.each([
        ['before the end', 29],
        ['after the end', 31],
    ])('%s: 999 stands in it', (_when, minutes) => {
        vi.useFakeTimers({ shouldAdvanceTime: false });
        signedIn(
            {
                sessionTimeout: {
                    idleMinutes: 30,
                    warnBeforeSeconds: 120,
                    keepaliveUrl: '/session/keepalive',
                    signOutUrl: '/sign-out',
                },
            },
            HERE,
        );
        renderKit(view());
        act(() => {
            vi.advanceTimersByTime(minutes * 60_000);
        });
        const numbers = [
            ...screen
                .getByRole('dialog')
                .querySelectorAll<HTMLAnchorElement>('a[href^="tel:"]'),
        ].map((one) => one.getAttribute('href'));

        expect(numbers).toEqual(['tel:999']);
    });
});

it('says whose referral this booking will be', () => {
    renderKit(
        view({ referral: { kind: 'referral', from: 'Dr. Farhana Haque' } }),
    );

    expect(
        screen.getByText(/Dr\. Farhana Haque asked you to see this doctor/),
    ).toBeVisible();
});
