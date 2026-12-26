// One press is one answer (WALK-W12A-5, 1 and 2). A press of Enter or Space never answers the question that it opened itself, not with its
// second half and not while the key is held; whoever presses Tab in between has decided. And two buttons of one window, closer and
// faster than anybody decides, pay nothing. The keys are those of the browser: Enter presses when it goes down and repeats, Space when
// it is let go.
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
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const startUrl = window.location.href;
const word = (key: string) => w('en', `booking_steps.${key}`);
const text = () => document.body.textContent;
const button = (key: string) =>
    browser.getByRole('button', { name: word(key), exact: true });
const focusOn = (key: string) => {
    const element = button(key).element() as HTMLElement;

    element.scrollIntoView({ block: 'center' });
    element.focus({ preventScroll: true });
};
const wait = (ms: number) =>
    act(() => new Promise((done) => setTimeout(done, ms)));
const question = () => document.querySelector('[data-state="open"][role]');

/** `[down, up]` as the browser driver writes them. It needs no `{}` for a space. */
const keys = {
    Enter: ['{Enter>}', '{/Enter}'],
    Space: ['{ >}', '{/ }'],
} as const;
type Key = keyof typeof keys;
const down = (key: Key) => act(() => userEvent.keyboard(keys[key][0]));
const up = (key: Key) => act(() => userEvent.keyboard(keys[key][1]));
const press = async (key: Key) => {
    await down(key);
    await up(key);
};
/** Held, as a keyboard repeats it, and not let go. In one call: the driver lets a key go before it presses it in the next one. */
const hold = async (key: Key) => {
    const began = performance.now();

    await act(() => userEvent.keyboard(keys[key][0].replace('>', '>2500')));
    // Longer than the time in which a second press counts as the same one.
    expect(performance.now() - began).toBeGreaterThan(600);
};

function clickAt([x, y]: readonly [number, number]) {
    document.elementFromPoint(x, y)?.dispatchEvent(
        new PointerEvent('click', {
            bubbles: true,
            cancelable: true,
            composed: true,
            clientX: x,
            clientY: y,
            detail: 1,
            pointerType: 'mouse',
        }),
    );
}

/** Two buttons that stand one above the other, pressed where they are next to each other. */
async function pressEdges(first: string, second: string, ms: number) {
    const upper = button(first).element().getBoundingClientRect();
    const lower = button(second).element().getBoundingClientRect();
    const x = upper.left + upper.width / 2;

    expect(lower.top - upper.bottom + 6).toBeLessThan(24);
    await act(async () => {
        clickAt([x, upper.bottom - 3]);
        await new Promise((done) => setTimeout(done, ms));
        clickAt([x, lower.top + 3]);
    });
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('never answers a question with the press that opened it, and pays nothing when two buttons are pressed at once', async () => {
    playMicrophone();
    let letGo = () => {};
    let gate: Promise<void> | undefined;
    const asked = playServer(({ method, path }) => ({
        after: method === 'GET' ? undefined : gate,
        page: path.endsWith('/pay')
            ? serverPage('patient/booking/show', STEPS, show)
            : path === HOME
              ? serverPage('patient/home', HOME)
              : serverPage('patient/booking/steps', STEPS, {
                    ...stepsPage,
                    consent: { ...consentStep, state: 'given', giveUrl: null },
                    ...(method === 'GET'
                        ? {}
                        : {
                              intake: {
                                  ...stepsPage.intake!,
                                  version: 'v1',
                                  answers: [
                                      { question: 'problem', answer: 'Fever' },
                                  ],
                              },
                          }),
                }),
    }));
    const paid = () => asked.filter(({ path }) => path.endsWith('/pay')).length;
    const answers = async () => {
        gate = undefined;
        letGo();
        await wait(60);
    };
    /** A recording that is not sent, typed words unless `isSaved`, "Pay" has the focus, and the line is slow from here. */
    const opened = async (isSaved = false) => {
        await openPage(HOME);
        await openPage(STEPS);
        if (!isSaved) {
            await userEvent.fill(document.querySelector('textarea')!, 'Fever');
        }
        await userEvent.click(button('voice.start'));
        await userEvent.click(button('voice.stop'));
        // The next press is no second half of these.
        await wait(550);
        focusOn('pay.practice_paid');
        asked.length = 0;
        gate = new Promise((done) => {
            letGo = done;
        });
    };
    /** The question, asked a while ago. */
    const askedFor = async (isSaved = false) => {
        await opened(isSaved);
        await press('Enter');
        await expect.element(button('pay.unsent_send')).toBeVisible();
        await wait(550);
    };
    const stillAsks = async (tried: string) => {
        await wait(300);
        expect(question()?.textContent, tried).toContain(
            word('pay.unsent_title'),
        );
        expect(asked, tried).toHaveLength(0);
    };
    const leave = async () => {
        await answers();
        await answers();
        if (question() !== null) {
            await wait(550);
            await userEvent.click(button('pay.unsent_back'));
        }
        await wait(550);
        // The recording goes with the page.
        act(() => router.visit(HOME));
        await userEvent.click(button('leave.go'));
        await expect.poll(() => window.location.pathname).toBe(HOME);
        await wait(550);
    };

    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/booking/steps': BookingSteps,
            'patient/booking/show': BookingShow,
        },
        serverPage('patient/home', HOME),
    );

    for (const width of [360, 1280]) {
        await browser.viewport(width, width === 360 ? 780 : 900);

        // A key does not know how wide the page is.
        for (const key of width === 360
            ? (['Enter', 'Space'] as const)
            : (['Enter'] as const)) {
            for (const ms of [40, 300]) {
                await opened();
                await press(key);
                await wait(ms);
                await press(key);
                await stillAsks(`${width} px, ${key} twice, ${ms} ms`);
                await leave();
            }

            await opened();
            await hold(key);
            // Enter opened it, Space opens it now.
            await up(key);
            await stillAsks(`${width} px, ${key} held`);

            // A second press that began at once and is held for long.
            await wait(550);
            await userEvent.click(button('pay.unsent_back'));
            await wait(550);
            focusOn('pay.practice_paid');
            await press(key);
            await wait(100);
            await hold(key);
            await up(key);
            await stillAsks(`${width} px, ${key}, then held`);

            // Let go, and pressed after the time: a decision.
            await wait(550);
            focusOn('pay.unsent_send');
            await press(key);
            expect(text(), `${width} px, ${key}, later`).toContain(
                word('pay.saving'),
            );
            for (let step = 0; step < 4; step++) {
                await answers();
            }
            await expect.poll(paid).toBe(1);

            // Tab in between: a decision, however fast.
            await opened();
            await press(key);
            await act(() => userEvent.keyboard('{Tab}'));
            expect(document.activeElement?.textContent).toBe(
                word('pay.unsent_without'),
            );
            await press(key);
            expect(text(), `${width} px, Tab and ${key}`).toContain(
                word('pay.saving'),
            );
            await answers();
            await expect.poll(paid).toBe(1);

            // Escape as well: "Pay" asks again.
            await opened();
            await press(key);
            await act(() => userEvent.keyboard('{Escape}'));
            await expect.poll(question).toBeNull();
            focusOn('pay.practice_paid');
            await press(key);
            await stillAsks(`${width} px, Escape and ${key}`);
            await leave();

            // A press of the mouse opened it.
            await opened();
            const box = button('pay.practice_paid')
                .element()
                .getBoundingClientRect();
            act(() =>
                clickAt([box.left + box.width / 2, box.top + box.height / 2]),
            );
            await press(key);
            await stillAsks(`${width} px, mouse and ${key}`);
            await leave();
        }

        // Held in the window itself: it presses nothing behind it.
        await askedFor();
        focusOn('pay.unsent_without');
        await hold('Enter');
        expect(text(), `${width} px, held on "without"`).toContain(
            word('pay.saving'),
        );
        expect(question()).toBeNull();
        await up('Enter');
        await answers();
        await expect.poll(paid).toBe(1);

        await askedFor();
        focusOn('pay.unsent_back');
        await hold('Enter');
        await up('Enter');
        await wait(300);
        expect(question(), `${width} px, held on "back"`).toBeNull();
        expect(asked).toHaveLength(0);
        await leave();

        for (const [first, second] of [
            ['pay.unsent_without', 'pay.unsent_back'],
            ['pay.unsent_send', 'pay.unsent_without'],
        ]) {
            for (const ms of [40, 90]) {
                const tried = `${width} px, ${first}, ${second}, ${ms} ms`;

                await askedFor();
                await pressEdges(first, second, ms);
                await expect
                    .poll(text, { message: tried })
                    .toContain(word('pay.stopped'));
                const before = asked.length;
                await answers();
                await answers();
                await wait(200);
                expect(paid(), tried).toBe(0);
                expect(asked, tried).toHaveLength(before);
                expect(text(), tried).toContain(word('pay.stopped'));
                await leave();
            }
        }

        // The other way round as well: "Go back" was meant, or "Pay without it"? Nothing is paid.
        await askedFor();
        await act(async () => {
            const back = button('pay.unsent_back')
                .element()
                .getBoundingClientRect();
            const without = button('pay.unsent_without')
                .element()
                .getBoundingClientRect();
            const x = back.left + back.width / 2;

            clickAt([x, back.top + 3]);
            await new Promise((done) => setTimeout(done, 40));
            clickAt([x, without.bottom - 3]);
        });
        await wait(300);
        expect(asked, `${width} px, "back", then "without"`).toHaveLength(0);
        await leave();

        // Nothing to save, so it is out at once: nobody can take it back, and no sentence says so.
        await askedFor(true);
        await pressEdges('pay.unsent_without', 'pay.unsent_back', 40);
        expect(paid(), `${width} px, out already`).toBe(1);
        expect(text()).toContain(word('pay.paying'));
        expect(text()).not.toContain(word('pay.stopped'));
        await answers();
        await expect.poll(text).not.toContain(word('pay.paying'));
        expect(paid()).toBe(1);
    }
}, 280_000);
