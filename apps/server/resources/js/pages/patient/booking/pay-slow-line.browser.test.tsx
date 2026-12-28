// "Pay" on a slow line, and then something else (WALK-W12A-3, finding 1): the walk was paid for under "Leave this page?" and under
// "Nothing was paid". Here every answer waits until the test lets it go, and what is counted are the requests to /pay. The real
// client of Inertia in a real browser; only the server is played.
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
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const WORDS = 'Fever since Friday';
const LIMIT = 'Try again in 12 minutes.';
const startUrl = window.location.href;
const word = (key: string) => w('en', `booking_steps.${key}`);
const text = () => document.body.textContent;
const heading = () => document.querySelector('h1')?.textContent;
const words = () => document.querySelector('textarea');
const question = () =>
    document.querySelector<HTMLElement>('[role="alertdialog"]');
/** What has the focus. Not the whole page: that is where it stands when nothing has it. */
const focused = () =>
    document.activeElement === document.body
        ? ''
        : document.activeElement?.textContent;
const button = (name: string) =>
    browser.getByRole('button', { name, exact: true });
const press = (name: string) => pressByHand(button(name));
/** The button of the page. The one of a question may have the same name. */
const pressTwice = (name: string) => userEvent.dblClick(button(name));
const settled = () => act(() => new Promise((done) => setTimeout(done, 250)));

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('pays nothing once the person has gone on to something else', async () => {
    playMicrophone();
    let width = 360;
    /** The answers that wait. */
    let waiting: ((how?: 'dies') => void)[] = [];
    let isSlow = false;
    /** The page behind a payment is over a limit. The payment itself is made. */
    let isLimited = false;
    const asked = playServer(({ method, path }) => {
        if (isLimited && method !== 'GET') {
            return {
                status: 429,
                isAfterRedirect: true,
                type: 'application/problem+json',
                body: JSON.stringify({ title: LIMIT }),
            };
        }
        const after =
            isSlow && method !== 'GET'
                ? new Promise<'dies' | void>((resolve) => {
                      waiting.push(resolve);
                  })
                : undefined;
        const steps = {
            ...stepsPage,
            consent: { ...consentStep, state: 'given', giveUrl: null },
            ...(method === 'GET'
                ? {}
                : {
                      intake: {
                          ...stepsPage.intake!,
                          version: 'v1',
                          answers: [{ question: 'problem', answer: WORDS }],
                      },
                  }),
        };

        return {
            after,
            page: path.endsWith('/pay')
                ? serverPage('patient/booking/show', STEPS, show)
                : path === HOME
                  ? serverPage('patient/home', HOME)
                  : serverPage('patient/booking/steps', STEPS, steps),
        };
    });
    const sent = (what: string) =>
        asked.filter(({ path }) => path === `${STEPS}/${what}`).length;
    /** The answer to what is on its way. */
    const arrives = async (how?: 'dies') => {
        await expect.poll(() => waiting.length).toBeGreaterThan(0);
        const all = waiting;
        waiting = [];
        await act(async () => {
            all.forEach((answer) => answer(how));
            await Promise.resolve();
        });
        await settled();
    };
    /** Everything that is still to come, comes. */
    const allArrives = async () => {
        for (let quiet = 0; quiet < 3;) {
            const all = waiting;
            waiting = [];
            all.forEach((answer) => answer());
            quiet = all.length === 0 ? quiet + 1 : 0;
            await act(() => new Promise((done) => setTimeout(done, 60)));
        }
    };
    const opened = async ({ records = false } = {}) => {
        isSlow = false;
        waiting = [];
        await openPage(HOME);
        await openPage(STEPS);
        await userEvent.fill(words()!, WORDS);

        if (records) {
            await press(word('voice.start'));
            await press(word('voice.stop'));
        }
        asked.length = 0;
        isSlow = true;
    };
    /** "Pay" is pressed, and the first thing waits for the line. */
    const waits = async (place: string) => {
        const records = place !== 'words';

        await opened({ records });
        await press(word('pay.practice_paid'));
        if (records) {
            await press(word('pay.unsent_send'));
        }
        await expect.poll(() => sent('intake')).toBe(1);
        if (place === 'recording') {
            await arrives();
            await expect.poll(() => sent('voice-note')).toBe(1);
        }
        expect(text()).toContain(word('pay.saving'));
    };
    const goHome = async () => {
        if (width === 360) {
            // The menu stands behind a button there: the same visit as its link.
            act(() => router.visit(HOME));
        } else {
            await userEvent.click(
                browser
                    .getByRole('link', {
                        name: w('en', 'nav.patient.home'),
                        exact: true,
                    })
                    .first(),
            );
        }
    };
    /** Leaves for good, whatever the page asks. */
    const left = async () => {
        await allArrives();
        expect(sent('pay')).toBe(0);
        act(() => router.visit(HOME));
        await settled();
        if (question() !== null) {
            await press(word('leave.go'));
        }
        await expect.poll(heading).toBe('The home page');
        await allArrives();
        expect(sent('pay')).toBe(0);
    };

    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/booking/steps': BookingSteps,
            'patient/booking/show': BookingShow,
        },
        serverPage('patient/home', HOME),
    );

    for (width of [360, 1280]) {
        await browser.viewport(width, 800);

        for (const place of ['words', 'words then recording', 'recording']) {
            // "Back", and the person stays.
            await waits(place);
            window.history.back();
            await expect.poll(question).not.toBeNull();
            expect(text()).not.toContain(word('pay.saving'));
            await allArrives();
            expect(sent('pay')).toBe(0);
            if (question() !== null) {
                await press(word('leave.stay'));
                await settled();
            }
            // Saved words stay saved, and the page says what became of the payment.
            expect(text()).toContain(word('pay.stopped'));
            expect(words()).toHaveValue(WORDS);
            expect(sent('intake')).toBe(1);
            await left();

            // Home, and the person goes.
            await waits(place);
            await goHome();
            await expect.poll(question).not.toBeNull();
            await press(word('leave.go'));
            await expect.poll(heading).toBe('The home page');
            await allArrives();
            expect(sent('pay')).toBe(0);

            // "Let this time go": its question claims nothing about a payment.
            await waits(place);
            await press(word('let_go.button'));
            await expect.poll(question).not.toBeNull();
            expect(question()).toHaveTextContent(word('let_go.body'));
            await allArrives();
            expect(question()).not.toBeNull();
            expect(sent('pay')).toBe(0);
            await press(word('let_go.keep'));
            await settled();
            expect(text()).toContain(word('pay.stopped'));
            await left();

            // "Stop", pressed twice.
            await waits(place);
            await pressTwice(word('pay.stop'));
            await expect.poll(text).toContain(word('pay.stopped'));
            // The button is gone, and the reading goes on at what became of it.
            expect(focused()).toContain(word('pay.stopped'));
            await left();
        }

        // "Start recording" while the words are on their way. What is said then is kept.
        await waits('words');
        await press(word('voice.start'));
        await expect.poll(text).toContain(word('voice.recording'));
        await allArrives();
        expect(sent('pay')).toBe(0);
        await press(word('voice.stop'));
        await expect.poll(text).toContain(word('pay.stopped'));
        expect(
            document.querySelector(
                `audio[aria-label="${word('voice.listen_taken')}"]`,
            ),
        ).not.toBeNull();
        await left();

        // A double press on "Pay" is one wish: nothing goes out before the words are safe, and then one payment.
        await opened();
        await pressTwice(word('pay.practice_paid'));
        await settled();
        expect(sent('pay')).toBe(0);
        expect(text()).toContain(word('pay.saving'));
        await arrives();
        await expect.poll(() => sent('pay')).toBe(1);

        // Now it is out. "Back" is told so, and no sentence says that nothing was paid.
        await expect.poll(text).toContain(word('pay.paying'));
        window.history.back();
        await expect.poll(question).not.toBeNull();
        expect(question()).toHaveTextContent(word('leave.payment'));
        expect(text()).not.toMatch(/nothing was paid/i);
        await press(word('leave.stay'));
        await settled();
        expect(document.body).not.toHaveTextContent(word('let_go.button'));
        await arrives();
        await expect.poll(heading).toBe(w('en', 'booking_mine.show.title'));
        expect(sent('pay')).toBe(1);

        // The line dies under the payment: nobody knows, and nothing is asked a second time by itself.
        await opened();
        await press(word('pay.practice_paid'));
        await arrives();
        await expect.poll(() => sent('pay')).toBe(1);
        await arrives('dies');
        await expect.poll(text).toContain(word('lost.payment'));
        // The line "on its way" had the focus and is gone.
        await expect.poll(focused).toContain(word('lost.payment'));
        // All of it can be seen, with the way to find out.
        await settled();
        expect(
            button(word('failed.look')).element().getBoundingClientRect()
                .bottom,
        ).toBeLessThanOrEqual(window.innerHeight);
        expect(text()).not.toMatch(/nothing was paid/i);
        await allArrives();
        expect(sent('pay')).toBe(1);

        // The page is left with the doubt, and the booking is opened again: it says so by itself (WALK-W12A-4, 1).
        isSlow = false;
        await openPage(HOME);
        await openPage(STEPS);
        expect(text()).toContain(word('pay.left'));
        expect(text()).not.toContain(word('let_go.button'));
        await press(word('failed.look'));
        await expect.poll(text).toContain(word('failed.not_paid'));
        expect(text()).not.toContain(word('pay.left'));
        await expect.poll(focused).toContain(word('failed.not_paid'));

        // The payment went through, and only the page behind it was refused: "too many tries" would be said about a payment that is made.
        isLimited = true;
        await press(word('pay.practice_paid'));
        await expect.poll(text).toContain(word('failed.payment'));
        await expect.poll(focused).toContain(word('failed.payment'));
        expect(text()).not.toContain(LIMIT);
        isLimited = false;
        await openPage(HOME);
        await openPage(STEPS);
        expect(text()).toContain(word('pay.left'));
        await press(word('failed.look'));
        await expect.poll(text).not.toContain(word('pay.left'));
    }
}, 180_000);
