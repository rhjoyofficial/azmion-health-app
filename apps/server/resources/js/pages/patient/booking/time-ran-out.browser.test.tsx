// The held time ran out on the server before the clock of the page said so (WALK-W12A-2, finding C). Whatever is sent then is
// answered with the page of a booking that was not paid in time, and that page takes the place of this one. Typed words are saved
// before a recording goes, and what is still nowhere else is not thrown away without the question. The real client of Inertia,
// only the server is played.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import { PAGE as STEPS, stepsPage } from '@/kit/booking/test-fixtures';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const startUrl = window.location.href;
const pages: Record<string, unknown> = {
    'patient/home': () => <h1>The home page</h1>,
    'patient/auth/sign-in': () => <h1>The sign-in page</h1>,
    'patient/booking/steps': BookingSteps,
    'patient/booking/show': BookingShow,
};
const word = (key: string) => w('en', `booking_steps.${key}`);
const heading = () => document.querySelector('h1')?.textContent;
const question = () =>
    document.querySelector<HTMLElement>('[role="alertdialog"]');
/** "What is wrong?" must be answered, "Which medicines" not. */
const [WRONG, MEDICINES] = [0, 1];
const field = (index: number) => document.querySelectorAll('textarea')[index];
const press = (name: string) =>
    pressByHand(browser.getByRole('button', { name, exact: true }));
const recording = () =>
    document.querySelector(`audio[aria-label="${word('voice.listen_taken')}"]`);
const settled = () => new Promise((done) => setTimeout(done, 250));

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('saves the words before the recording goes, and asks before anything that is nowhere else is gone', async () => {
    await browser.viewport(1280, 900);
    playMicrophone();
    let answer: 'expired' | 'signed out' = 'expired';
    let isOpened = false;
    let refusal: Record<string, string> = {};
    const asked = playServer(({ method, path }) => {
        if (path === HOME) {
            isOpened = false;

            return { page: serverPage('patient/home', HOME) };
        }
        if (method === 'GET' && !isOpened) {
            isOpened = true;

            return {
                page: serverPage('patient/booking/steps', STEPS, stepsPage),
            };
        }

        return {
            page:
                answer === 'signed out'
                    ? serverPage('patient/auth/sign-in', '/app/sign-in')
                    : serverPage('patient/booking/show', STEPS, {
                          ...show,
                          errors: refusal,
                          booking: { ...show.booking, status: 'expired' },
                      }),
        };
    });
    const sent = () =>
        asked
            .filter(({ method }) => method !== 'GET')
            .map(({ path }) => path.replace(`${STEPS}/`, ''));
    const opened = async ({ records = false } = {}) => {
        await openPage(HOME);
        await openPage(STEPS);
        asked.length = 0;

        if (records) {
            await press(word('voice.start'));
            await press(word('voice.stop'));
            await expect.poll(recording).not.toBeNull();
        }
    };
    const isExpiredPage = () =>
        expect.poll(heading).toBe(w('en', 'booking_mine.show.title'));
    await startApp(pages, serverPage('patient/home', HOME));

    // The way of the walk: the words first, then the recording. Nothing is lost, so nobody is asked.
    await opened({ records: true });
    await userEvent.fill(field(WRONG), 'Fever since Friday');
    await press(word('voice.send'));
    await isExpiredPage();
    expect(sent()).toEqual(['intake', 'voice-note']);
    expect(question()).toBeNull();

    // The words cannot be saved yet: the recording goes all the same, without a word of blame at the form. The page that comes
    // waits for the answer.
    await opened({ records: true });
    await userEvent.fill(field(MEDICINES), 'Paracetamol');
    await press(word('voice.send'));
    await expect.poll(question).not.toBeNull();
    expect(sent()).toEqual(['voice-note']);
    expect(question()).toHaveTextContent(word('leave.words'));
    await press(word('leave.stay'));
    await settled();
    expect(field(MEDICINES)).toHaveValue('Paracetamol');
    expect(field(WRONG)).not.toHaveAttribute('aria-invalid', 'true');
    expect(recording()).toBeNull();
    // Another write asks again, and now the person leaves.
    await userEvent.click(browser.getByRole('checkbox'));
    await press(word('consent.give'));
    await expect.poll(question).not.toBeNull();
    await press(word('leave.go'));
    await isExpiredPage();

    // The other way round: the words are saved, and the recording is not sent.
    await opened({ records: true });
    await userEvent.fill(field(WRONG), 'Fever since Friday');
    await press(word('form.save'));
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.recording'));
    await press(word('leave.stay'));
    await settled();
    expect(recording()).not.toBeNull();
    await press(word('voice.send'));
    await isExpiredPage();

    // A recording that the server refuses is still nowhere else.
    refusal = { recording: 'It is too late for a recording.' };
    await opened({ records: true });
    await press(word('voice.send'));
    await expect.poll(question).not.toBeNull();
    expect(question()).toHaveTextContent(word('leave.recording'));
    await press(word('leave.stay'));
    await expect
        .poll(() => document.body.textContent)
        .toContain('It is too late for a recording.');
    expect(recording()).not.toBeNull();
    await press(word('voice.send'));
    await expect.poll(question).not.toBeNull();
    await press(word('leave.go'));
    await isExpiredPage();
    refusal = {};

    // "Let this time go" was the answer already.
    await opened();
    await userEvent.fill(field(MEDICINES), 'Paracetamol');
    await press(word('let_go.button'));
    await pressByHand(
        browser
            .getByRole('alertdialog')
            .getByRole('button', { name: word('let_go.button') }),
    );
    await isExpiredPage();

    // The end of a session is never held up.
    await opened({ records: true });
    await userEvent.fill(field(WRONG), 'Fever since Friday');
    answer = 'signed out';
    await press(word('form.save'));
    await expect.poll(heading).toBe('The sign-in page');
    expect(question()).toBeNull();
});
