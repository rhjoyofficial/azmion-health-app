// The server fails while a page sends something (WALK-W12A-2, finding A). With debug off its answer is ANOTHER page of Inertia, and
// a page that is swapped has lost its words and its recording. So this test plays exactly that answer, under the real client: a
// stand-in that calls "failed" cannot show it.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import {
    PAGE as STEPS,
    consentStep,
    stepsPage,
} from '@/kit/booking/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer, playedFailure } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import ErrorScreen from '@/pages/error';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const LIMIT = 'Try again in 12 minutes.';
const SHOW = '/app/people/p1/bookings/b2';
const startUrl = window.location.href;
const pages: Record<string, unknown> = {
    'patient/home': () => <h1>The home page</h1>,
    'patient/booking/steps': BookingSteps,
    'patient/booking/show': BookingShow,
    error: ErrorScreen,
};
const given = {
    ...stepsPage,
    consent: { ...consentStep, state: 'given' as const, giveUrl: null },
};

const word = (key: string) => w('en', `booking_steps.${key}`);
const text = () => document.body.textContent;
const heading = () => document.querySelector('h1')?.textContent;
const words = () => document.querySelector('textarea');
const press = (name: string) =>
    userEvent.click(browser.getByRole('button', { name, exact: true }));
const question = () =>
    document.querySelector<HTMLElement>('[role="alertdialog"]');
const recording = () =>
    document.querySelector(`audio[aria-label="${word('voice.listen_taken')}"]`);

/** The page is still there, and everything that is only there. */
function keptAll() {
    expect(window.location.pathname).toBe(STEPS);
    expect(words()).toHaveValue('Fever since Friday');
    expect(recording()).not.toBeNull();
}

/** The part that sent says it. The words for the whole app do not come as well. */
function isSaidOnce() {
    expect(document.querySelector('[data-testid="kit-toast"]')).toBeNull();
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('keeps the page, the words and the recording, whatever was sent', async () => {
    await browser.viewport(1280, 900);
    playMicrophone();
    let status = 500;
    let isReadable = true;
    let isAfterRedirect = false;
    let steps: object = stepsPage;
    let paid = false;
    const asked = playServer((one, headers) => {
        const { method, path } = one;

        // The write went through or was refused, and the page the browser was sent on to failed.
        if (method !== 'GET' && isAfterRedirect) {
            return status === 429
                ? {
                      status,
                      isAfterRedirect,
                      type: 'application/problem+json',
                      body: JSON.stringify({ title: LIMIT }),
                  }
                : {
                      status,
                      isAfterRedirect,
                      page: serverPage('error', path, {
                          status,
                          lastPage: STEPS,
                      }),
                  };
        }
        if (method !== 'GET' || !isReadable) {
            return playedFailure(
                one,
                headers,
                serverPage('error', path, { status: 500, lastPage: STEPS }),
                status,
            );
        }
        if (path === SHOW || paid) {
            return { page: serverPage('patient/booking/show', path, show) };
        }

        return {
            page:
                path === HOME
                    ? serverPage('patient/home', HOME)
                    : serverPage('patient/booking/steps', STEPS, steps),
        };
    });
    await startApp(pages, serverPage('patient/home', HOME));
    await openPage(STEPS);
    await userEvent.fill(words()!, 'Fever since Friday');
    await press(word('voice.start'));
    await press(word('voice.stop'));

    // The recording, by our server and by the web server in front.
    for (status of [500, 503, 502, 504]) {
        await press(word('voice.send'));
        await expect.poll(text).toContain(word('failed.recording'));
        keptAll();
        isSaidOnce();
    }
    status = 500;

    // The words.
    await press(word('form.save'));
    await expect.poll(text).toContain(word('failed.typed_words'));
    keptAll();

    // The same with the error page behind the write: nobody knows, and nothing looks done.
    isAfterRedirect = true;
    for (const [name, says] of [
        ['voice.send', 'failed.recording'],
        ['form.save', 'failed.typed_words'],
    ] as const) {
        const before = asked.length;
        await press(word(name));
        // A recording sends the words first.
        await expect
            .poll(() => asked.length)
            .toBe(before + (name === 'voice.send' ? 2 : 1));
        await expect.poll(text).toContain(word(says));
        expect(question()).toBeNull();
        keptAll();
        isSaidOnce();
    }
    isAfterRedirect = false;

    // The consent.
    await userEvent.click(browser.getByRole('checkbox'));
    await press(word('consent.give'));
    await expect.poll(text).toContain(word('failed.try_again'));
    keptAll();

    // "Send it, then pay": the sentence of the walk that nobody ever saw.
    steps = given;
    await reloaded();
    await press(word('pay.practice_paid'));
    await press(word('pay.unsent_send'));
    await expect.poll(text).toContain(word('pay.unsent_unknown'));
    keptAll();
    expect(asked.map(({ path }) => path)).not.toContain(`${STEPS}/pay`);

    // "Pay" itself: nobody knows, and the page of the booking tells it.
    await press(word('pay.practice_paid'));
    await press(word('pay.unsent_without'));
    await expect.poll(text).toContain(word('pay.form_not_saved'));
    await press(word('pay.practice_paid'));
    await press(word('pay.unsent_without'));
    await expect.poll(text).toContain(word('failed.payment'));
    expect(text()).not.toContain(word('pay.unsent_failed'));
    keptAll();
    isSaidOnce();
    // The payment went through, and the page behind it failed or was refused: over a limit, gone, not allowed.
    for (const behind of [500, 429, 404, 403]) {
        await press(word('failed.look'));
        await expect.poll(text).toContain(word('failed.not_paid'));
        isAfterRedirect = true;
        status = behind;
        await press(word('pay.practice_paid'));
        await press(word('pay.unsent_without'));
        await expect.poll(text).toContain(word('failed.payment'));
        expect(text()).not.toContain(LIMIT);
        keptAll();
        isSaidOnce();
        isAfterRedirect = false;
        status = 500;
    }
    // It still fails when the person looks: nothing is lost by looking.
    isReadable = false;
    const before = asked.length;
    await press(word('failed.look'));
    await expect.poll(() => asked.length).toBe(before + 1);
    await expect.poll(text).toContain(word('failed.payment'));
    keptAll();
    isReadable = true;
    await press(word('failed.look'));
    await expect.poll(text).toContain(word('failed.not_paid'));
    keptAll();
    await press(word('pay.practice_paid'));
    await press(word('pay.unsent_without'));
    await expect.poll(text).toContain(word('failed.payment'));
    paid = true;
    // It is paid now, and the words and the recording are still nowhere else: the page asks before it goes (WALK-W12A-3, 5).
    await press(word('failed.look'));
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.both'));
    await press(word('leave.stay'));
    await expect.poll(question).toBeNull();
    keptAll();
    await press(word('failed.look'));
    await expect.poll(question).not.toBeNull();
    await press(word('leave.go'));
    await expect.poll(heading).toBe(w('en', 'booking_mine.show.title'));

    // A cancel of a paid consult, with words that are not saved.
    await openPage(SHOW);
    await userEvent.fill(words()!, 'Pain');
    await press(w('en', 'booking_mine.cancel.open'));
    await press(w('en', 'booking_mine.cancel.confirm'));
    await expect.poll(text).toContain(w('en', 'booking_mine.lost.failed'));
    expect(words()).toHaveValue('Pain');
    isReadable = false;
    await press(w('en', 'booking_mine.lost.look'));
    await expect.poll(() => asked.at(-1)?.method).toBe('GET');
    await expect.poll(text).toContain(w('en', 'booking_mine.lost.failed'));
    expect(words()).toHaveValue('Pain');
    isReadable = true;
    await press(w('en', 'booking_mine.lost.look'));
    await expect.poll(text).not.toContain(w('en', 'booking_mine.lost.failed'));
    expect(words()).toHaveValue('Pain');
});

/** The page asks for itself again, with everything that is typed kept (as after a save). */
async function reloaded() {
    const { router } = await import('@inertiajs/react');

    await new Promise<void>((resolve) => {
        router.reload({ onFinish: () => resolve() });
    });
}
