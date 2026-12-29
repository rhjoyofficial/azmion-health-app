// Where the focus stands after a press on a booking page (WALK-W12A-2, finding F). A browser takes it off a button that is shut or
// taken away, and only a real one shows that. The real client of Inertia, only the server is played.
import { router } from '@inertiajs/react';
import { act } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import {
    PAGE as STEPS,
    consentStep,
    stepsPage,
} from '@/kit/booking/test-fixtures';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { BookingTimesPage } from '@/types/booking-pages';
import { show } from './mine-fixtures';
import BookingShow from './show';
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
    // Enough of them that the button stands a screen below the refusal.
    times: Array.from({ length: 24 }, (_all, index) => ({
        id: `t${index}`,
        startsAt: `2027-01-16T${String(6 + Math.floor(index / 4)).padStart(2, '0')}:${String((index % 4) * 15).padStart(2, '0')}:00Z`,
        endsAt: `2027-01-16T${String(6 + Math.floor(index / 4)).padStart(2, '0')}:${String((index % 4) * 15 + 10).padStart(2, '0')}:00Z`,
        modes: ['audio' as const],
        prices: { video: null, audio: 700 },
    })),
    holdMinutes: 10,
    bookUrl: '/app/people/p1/bookings',
    dangerCheckId: 'c1',
    bookingsUrl: '/app/people/p2/bookings',
    startUrl: '/app/people/p1/book',
    doctorsUrl: '/app/people/p1/book/doctors',
    emergencyUrl: '/app/people/p1/emergency',
};
const LIMIT = 'Try again in 12 minutes.';
const word = (key: string) => w('en', `booking_steps.${key}`);
const press = (name: string) =>
    pressByHand(browser.getByRole('button', { name, exact: true }));
/** What has the focus. Not the whole page: that is where it stands when nothing has it. */
const focused = () =>
    document.activeElement === document.body
        ? ''
        : document.activeElement?.textContent;

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('stands on the refusal, on the next button of the recorder, and the safe answer comes first', async () => {
    await browser.viewport(360, 780);
    playMicrophone();
    let isBroken = false;
    let isPaid = false;
    let isLimited = false;
    let steps: object = stepsPage;
    playServer(({ method, path }) => ({
        ...(isBroken ? { status: 500, body: '<h1>Server Error</h1>' } : {}),
        ...(isLimited
            ? {
                  status: 429,
                  type: 'application/problem+json',
                  body: JSON.stringify({ title: LIMIT }),
              }
            : {}),
        page:
            isBroken || isLimited
                ? undefined
                : path === HOME
                  ? serverPage('patient/home', HOME)
                  : isPaid && path.startsWith(STEPS)
                    ? serverPage('patient/booking/show', STEPS, {
                          ...show,
                          errors: { let_go: 'It was already paid.' },
                      })
                    : path === STEPS
                      ? serverPage('patient/booking/steps', STEPS, steps)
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
            'patient/booking/show': BookingShow,
        },
        serverPage('patient/home', HOME),
    );

    // Pressed twice: the same words are said again, and are found again.
    await openPage(TIMES);
    await press('4:30 pm');
    for (let time = 0; time < 3; time++) {
        // The person has scrolled down to the button.
        window.scrollTo(0, document.documentElement.scrollHeight);
        await drawn();
        await press(w('en', 'booking_find.times.book'));
        await expect.poll(focused).toContain('Too many unpaid bookings.');
        expect(document.activeElement).toHaveAttribute('role', 'alert');
        // Under the fixed title bar nothing can be read (WALK-W12A-3, 7).
        await drawn();
        const bar = document.querySelector('header')!.getBoundingClientRect();
        const box = document.activeElement!.getBoundingClientRect();
        expect(box.top).toBeGreaterThanOrEqual(bar.bottom - 1);
        expect(box.bottom).toBeLessThanOrEqual(window.innerHeight);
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

    // A save that failed (WALK-W12A-3, 8): the words of the page have it, not nothing.
    await openPage(STEPS);
    isBroken = true;
    await userEvent.fill(document.querySelector('textarea')!, 'Fever');
    await press(word('form.save'));
    await expect.poll(focused).toContain(word('failed.typed_words'));
    await userEvent.click(browser.getByRole('checkbox'));
    await press(word('consent.give'));
    await expect.poll(focused).toContain(word('failed.try_again'));
    // Whoever goes on writing meanwhile is not taken away from it.
    await userEvent.fill(document.querySelectorAll('textarea')[1], 'None');
    await press(word('form.save'));
    await userEvent.click(document.querySelectorAll('textarea')[1]);
    await expect
        .poll(() => document.body.textContent)
        .toContain(word('failed.typed_words'));
    isBroken = false;
    act(() => router.visit(HOME));
    await press(word('leave.go'));
    await expect.poll(() => window.location.pathname).toBe(HOME);

    steps = {
        ...stepsPage,
        consent: { ...consentStep, state: 'given', giveUrl: null },
    };
    await openPage(STEPS);
    // "Let this time go", and it was paid in another window: the page that opens says why it was not (WALK-W12A-4, 1).
    window.scrollTo(0, document.documentElement.scrollHeight);
    isPaid = true;
    await press(word('let_go.button'));
    await pressByHand(
        browser
            .getByRole('alertdialog')
            .getByRole('button', { name: word('let_go.button') }),
    );
    await expect.poll(focused).toContain('It was already paid.');
    await drawn();
    const said = document.activeElement!.getBoundingClientRect();
    expect(said.top).toBeGreaterThanOrEqual(
        document.querySelector('header')!.getBoundingClientRect().bottom - 1,
    );
    expect(said.bottom).toBeLessThanOrEqual(window.innerHeight);
    expect(focused()).toContain('If you cancel now, you get 600৳');
    isPaid = false;
    await openPage(HOME);
    await openPage(STEPS);

    isBroken = true;
    await press(word('pay.practice_paid'));
    await expect.poll(focused).toContain(word('failed.payment'));
    isBroken = false;
    await press(word('failed.look'));
    await expect.poll(focused).toContain(word('failed.not_paid'));

    // "Pay" was turned away at the door: the line at the button has the focus, also the second time. The toast goes away by itself.
    isLimited = true;
    for (let time = 0; time < 2; time++) {
        await press(word('pay.practice_paid'));
        await expect.poll(focused).toContain(LIMIT);
        await drawn();
        const box = document.activeElement!.getBoundingClientRect();
        expect(box.top).toBeGreaterThanOrEqual(
            document.querySelector('header')!.getBoundingClientRect().bottom -
                1,
        );
        expect(box.bottom).toBeLessThanOrEqual(window.innerHeight);
        expect(document.body).not.toHaveTextContent(word('failed.payment'));
    }
    isLimited = false;

    // "Pay" that ends with the words or the recording: what it says is seen, with the focus, although the part above has news of its own
    // (WALK-W12A-4, 3).
    const inView = () => {
        const box = document.activeElement!.getBoundingClientRect();
        const bar = document.querySelector('header')!.getBoundingClientRect();

        return box.top >= bar.bottom - 1 && box.bottom <= window.innerHeight;
    };
    isBroken = true;
    for (const [width, height] of [
        [360, 780],
        [1280, 900],
        [1280, 600],
    ]) {
        await browser.viewport(width, height);
        await userEvent.fill(
            document.querySelector('textarea')!,
            `Fever ${width} ${height}`,
        );
        await press(word('pay.practice_paid'));
        await expect.poll(focused).toContain(word('pay.form_not_saved'));
        await drawn();
        expect(inView(), `words, ${width} x ${height}`).toBe(true);
        expect(document.body.textContent).toContain(word('failed.typed_words'));
    }
    await press(word('voice.start'));
    await press(word('voice.stop'));
    for (const [width, height] of [
        [360, 780],
        [1280, 900],
        [1280, 600],
    ]) {
        await browser.viewport(width, height);
        await press(word('pay.practice_paid'));
        await press(word('pay.unsent_send'));
        await expect.poll(focused).toContain(word('pay.unsent_unknown'));
        await drawn();
        expect(inView(), `recording, ${width} x ${height}`).toBe(true);
    }
});
