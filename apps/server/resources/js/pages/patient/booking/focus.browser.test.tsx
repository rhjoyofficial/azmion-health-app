// Where the focus stands after a press on a booking page (WALK-W12A-2, finding F). A browser takes it off a button that is shut or
// taken away, and only a real one shows that. The real client of Inertia, only the server is played.
import { router } from '@inertiajs/react';
import { act } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import { PAGE as STEPS, stepsPage } from '@/kit/booking/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { BookingTimesPage } from '@/types/booking-pages';
import BookingSteps from './steps';
import BookingTimes from './times';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const TIMES = '/app/people/p1/book/doctors/d1';
const startUrl = window.location.href;
const times: BookingTimesPage = {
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
    days: [{ day: '2027-01-16', free: 1 }],
    times: [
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
    bookingsUrl: '/app/people/p2/bookings',
    startUrl: '/app/people/p1/book',
    doctorsUrl: '/app/people/p1/book/doctors',
    emergencyUrl: '/app/people/p1/emergency',
};
const word = (key: string) => w('en', `booking_steps.${key}`);
const press = (name: string) =>
    userEvent.click(browser.getByRole('button', { name, exact: true }));
const focused = () => document.activeElement?.textContent;

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('stands on the refusal, on the next button of the recorder, and the safe answer comes first', async () => {
    await browser.viewport(360, 780);
    playMicrophone();
    playServer(({ method, path }) => ({
        page:
            path === HOME
                ? serverPage('patient/home', HOME)
                : path === STEPS
                  ? serverPage('patient/booking/steps', STEPS, stepsPage)
                  : path.startsWith(STEPS)
                    ? serverPage('patient/booking/steps', STEPS, {
                          ...stepsPage,
                          errors: { recording: 'It could not be read.' },
                      })
                    : serverPage('patient/booking/times', TIMES, {
                          ...times,
                          errors:
                              method === 'GET'
                                  ? {}
                                  : { unpaid: 'Too many unpaid bookings.' },
                      }),
    }));
    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/booking/steps': BookingSteps,
            'patient/booking/times': BookingTimes,
        },
        serverPage('patient/home', HOME),
    );

    // Pressed twice: the same words are said again, and are found again.
    await openPage(TIMES);
    await press('4:30 pm');
    for (let time = 0; time < 2; time++) {
        await press(w('en', 'booking_find.times.book'));
        await expect.poll(focused).toContain('Too many unpaid bookings.');
        expect(document.activeElement).toHaveAttribute('role', 'alert');
        await userEvent.tab();
        expect(document.activeElement).toHaveAttribute(
            'href',
            times.bookingsUrl,
        );
    }

    await openPage(STEPS);
    await press(word('voice.start'));
    await expect.poll(focused).toBe(word('voice.stop'));
    await userEvent.keyboard('{Enter}');
    await expect.poll(focused).toBe(word('voice.send'));
    await userEvent.keyboard('{Enter}');
    await expect
        .poll(() => document.body.textContent)
        .toContain('It could not be read.');
    await expect.poll(focused).toBe(word('voice.send'));

    // The question before the recording is left behind: read from above, "Stay here" comes first.
    act(() => router.visit(HOME));
    const top = (name: string) =>
        browser
            .getByRole('button', { name, exact: true })
            .element()
            .getBoundingClientRect().top;
    await expect.poll(focused).toBe(word('leave.stay'));
    expect(top(word('leave.stay'))).toBeLessThan(top(word('leave.go')));
    await press(word('leave.go'));
    await expect.poll(() => window.location.pathname).toBe(HOME);
});
