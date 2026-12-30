// Leaving a booking page inside the app with words or a recording that are nowhere else (WALK-W12A, finding 2). A menu link and
// the browser's "Back" ask first, "stay" is the default. The emergency page, 999, signing out and the end of a session are
// never held up. Only a real browser with the real client of Inertia can prove it; the server is played.
import { act } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import { PAGE as STEPS, stepsPage } from '@/kit/booking/test-fixtures';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { BookingEmergencyPage } from '@/types/booking-pages';
import BookingEmergency from './emergency';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const SHOW = '/app/people/p1/bookings/b2';
const startUrl = window.location.href;
const emergency: BookingEmergencyPage = {
    barName: null,
    help: { number: '999', helplines: [], hospitals: [] },
    place: null,
    areasUrl: '/areas',
    leftUrl: null,
    doctorNowUrl: null,
    homeUrl: HOME,
};
const pages: Record<string, unknown> = {
    'patient/home': () => <h1>The home page</h1>,
    'patient/auth/sign-in': () => <h1>The sign-in page</h1>,
    'patient/booking/emergency': BookingEmergency,
    'patient/booking/show': BookingShow,
    'patient/booking/steps': BookingSteps,
};

const word = (key: string) => w('en', `booking_steps.${key}`);
const question = () =>
    document.querySelector<HTMLElement>('[role="alertdialog"]');
const here = () => window.location.pathname;
const heading = () => document.querySelector('h1')?.textContent;
const words = () => document.querySelector('textarea');
const press = (name: string) =>
    pressByHand(browser.getByRole('button', { name, exact: true }));
const follow = (name: string) =>
    pressByHand(browser.getByRole('link', { name, exact: true }).first());
/** Long enough for Inertia to read a page from the encrypted history and to draw it. */
const settled = () => act(() => new Promise((done) => setTimeout(done, 250)));

async function typed(text = 'Fever since Friday') {
    await openPage(HOME);
    await openPage(STEPS);
    await userEvent.fill(words()!, text);
}

/** Home, and the words of the page are given up. */
async function givenUp() {
    await follow(w('en', 'nav.patient.home'));
    await expect.poll(question).not.toBeNull();
    await press(word('leave.go'));
    await expect.poll(heading).toBe('The home page');
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('asks before unsaved words or a recording are left behind, and never on the way to help or out', async () => {
    await browser.viewport(1280, 900);
    playMicrophone();
    let ended = false;
    const asked = playServer(({ method, path }) => {
        if (ended || path === '/sign-out') {
            return { page: serverPage('patient/auth/sign-in', '/app/sign-in') };
        }
        if (path === stepsPage.emergencyUrl) {
            return {
                page: serverPage(
                    'patient/booking/emergency',
                    path,
                    emergency as object,
                ),
            };
        }
        if (path === SHOW) {
            return { page: serverPage('patient/booking/show', SHOW, show) };
        }

        return {
            page:
                path === HOME
                    ? serverPage('patient/home', HOME)
                    : serverPage('patient/booking/steps', STEPS, {
                          ...stepsPage,
                          sessionTimeout: {
                              idleMinutes: 30,
                              warnBeforeSeconds: 120,
                              keepaliveUrl: '/session/keepalive',
                              signOutUrl: '/sign-out',
                          },
                          ...(method === 'GET'
                              ? {}
                              : {
                                    intake: {
                                        ...stepsPage.intake!,
                                        version: 'v1',
                                        answers: [
                                            {
                                                question: 'problem',
                                                answer: 'Fever since Friday',
                                            },
                                        ],
                                    },
                                }),
                      }),
        };
    });
    await startApp(pages, serverPage('patient/home', HOME));
    const menu = w('en', 'nav.patient.home');

    // Nothing typed: nobody is asked.
    await openPage(STEPS);
    await follow(menu);
    await expect.poll(here).toBe(HOME);

    // A menu link. "Stay" has the focus and gives the words back as they were.
    await typed();
    let before = asked.length;
    await follow(menu);
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.words'));
    expect(document.activeElement).toHaveTextContent(word('leave.stay'));
    await press(word('leave.stay'));
    await expect.poll(question).toBeNull();
    expect(asked).toHaveLength(before);
    expect(here()).toBe(STEPS);
    expect(words()).toHaveValue('Fever since Friday');

    // "Back" of the browser: the same question, and the address is the one of the page that is shown.
    window.history.back();
    await expect.poll(question).not.toBeNull();
    await settled();
    expect(here()).toBe(STEPS);
    await press(word('leave.stay'));
    await settled();
    expect(here()).toBe(STEPS);
    expect(words()).toHaveValue('Fever since Friday');
    // Again: the first answer was for that time only. Now the person leaves.
    window.history.back();
    await expect.poll(question).not.toBeNull();
    await settled();
    await press(word('leave.go'));
    await expect.poll(heading).toBe('The home page');
    expect(here()).toBe(HOME);
    // And "Forward" goes there again, without the words.
    window.history.forward();
    await expect.poll(here).toBe(STEPS);
    await expect.poll(() => words()?.value).toBe('');

    // "Forward" is asked as well, and comes back to the right page.
    await openPage(HOME);
    window.history.back();
    await expect.poll(() => words()?.value).toBe('');
    await userEvent.fill(words()!, 'Cough');
    window.history.forward();
    await expect.poll(question).not.toBeNull();
    await settled();
    expect(here()).toBe(STEPS);
    expect(words()).toHaveValue('Cough');
    await press(word('leave.go'));
    await expect.poll(heading).toBe('The home page');

    // Saved words need no question.
    await typed();
    await press(word('form.save'));
    await expect
        .poll(() => document.body.textContent)
        .toContain(word('form.saved'));
    await follow(menu);
    await expect.poll(heading).toBe('The home page');

    // A recording.
    await openPage(STEPS);
    await press(word('voice.start'));
    await press(word('voice.stop'));
    await follow(menu);
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.recording'));
    await press(word('leave.stay'));
    await userEvent.fill(words()!, 'Fever');
    await follow(menu);
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.both'));
    await press(word('leave.go'));
    await expect.poll(heading).toBe('The home page');

    // The emergency page comes at once, by its link and by "Back".
    await typed();
    await follow(word('emergency.more'));
    await expect.poll(here).toBe(stepsPage.emergencyUrl);
    expect(question()).toBeNull();
    await openPage(STEPS);
    await userEvent.fill(words()!, 'Fever');
    window.history.back();
    await expect.poll(heading).toBe(w('en', 'booking_find.emergency.title'));
    expect(question()).toBeNull();

    // 999: the browser does not ask whether to leave the page either.
    await typed();
    const stops: boolean[] = [];
    const watch = (event: Event) => stops.push(event.defaultPrevented);
    window.addEventListener('beforeunload', watch);
    await userEvent.click(
        document.querySelector<HTMLElement>('main a[href="tel:999"]')!,
    );
    await settled();
    expect(stops).not.toContain(true);
    expect(question()).toBeNull();
    // Closing the page is still asked about, also right after a call that did not leave it.
    const closing = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(closing);
    expect(closing.defaultPrevented).toBe(true);
    window.removeEventListener('beforeunload', watch);

    await givenUp();

    // A jump inside the page and "Back" from it: the page is the same one, with its words.
    await openPage(SHOW);
    await userEvent.fill(document.querySelectorAll('textarea')[0], 'Pain');
    window.location.hash = 'another-time';
    await settled();
    window.history.back();
    await settled();
    expect(question()).toBeNull();
    expect(words()).toHaveValue('Pain');
    await givenUp();

    // The session has ended: the page asks for itself again and lands on the sign-in page.
    await typed();
    ended = true;
    before = asked.length;
    await openPageOfSignIn(STEPS);
    expect(asked).toHaveLength(before + 1);
    expect(question()).toBeNull();
    ended = false;

    // Signing out.
    await typed();
    await userEvent.click(
        browser.getByRole('button', { name: w('en', 'nav.sign_out') }).first(),
    );
    await expect.poll(heading).toBe('The sign-in page');
    expect(question()).toBeNull();
});

/** What "Sign in again" of the window does (kit/auth/session-timeout-dialog.tsx). */
async function openPageOfSignIn(url: string) {
    const { router } = await import('@inertiajs/react');
    router.visit(url);
    await expect.poll(heading).toBe('The sign-in page');
}
