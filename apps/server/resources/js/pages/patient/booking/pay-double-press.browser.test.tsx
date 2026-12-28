// A quick second press on the button that pays is one press of a hand that is not steady, never a "Stop" (WALK-W12A-4, 2). The window
// with the question goes away in between, so the second one may fall on the same button, on what stands behind it, or on nothing.
// Every other button still ends the wish. A real browser, because only there things stand somewhere and take time to go away.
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
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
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
const wait = (ms: number) => new Promise((done) => setTimeout(done, ms));

type How = 'mouse' | 'touch' | 'keyboard';

/** What a browser makes of a press, and what it fell on. A finger counts from one again each time, a key has no place. */
function pressAt(
    how: How,
    x: number,
    y: number,
    count: number,
): Element | null {
    const target =
        how === 'keyboard'
            ? document.activeElement
            : document.elementFromPoint(x, y);

    if (target === null || target.matches(':disabled')) {
        return null;
    }

    const all = {
        bubbles: true,
        cancelable: true,
        composed: true,
        clientX: how === 'keyboard' ? 0 : x,
        clientY: how === 'keyboard' ? 0 : y,
        pointerType: how === 'keyboard' ? '' : how,
    };

    // The window that goes away knows a press by its beginning (kit/feedback/nothing-behind.ts).
    if (how !== 'keyboard') {
        for (const type of ['pointerdown', 'pointerup']) {
            target.dispatchEvent(new PointerEvent(type, all));
        }
    }

    target.dispatchEvent(
        new PointerEvent('click', {
            ...all,
            detail: how === 'mouse' ? count : how === 'touch' ? 1 : 0,
        }),
    );

    return target;
}

/**
 * In the browser tests no animation takes time, so a window that closes is gone with the next picture. A person sees it fade away and
 * can still press on it. With this it takes its time here too, and longer than in the app: a PC may be busy.
 */
function windowsTakeTime(): () => void {
    const style = document.createElement('style');
    style.textContent =
        '[role="alertdialog"][data-state="closed"] { animation-duration: 400ms !important; }';
    document.head.append(style);

    return () => style.remove();
}

const placeOf = (key: string) => {
    const box = button(key).element().getBoundingClientRect();

    return [box.left + box.width / 2, box.top + box.height / 2] as const;
};

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('pays once after a double press, and never after another button', async () => {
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
        await act(() => wait(60));
    };
    let hadWindow = false;
    /** Typed words, a recording when the question has to come, and the line is slow from here. */
    const opened = async (asks: boolean) => {
        if (hadWindow) {
            // Where the window of the round before stood, nothing hears a press for half a second. This is another hand.
            await wait(550);
        }
        hadWindow = asks;
        await openPage(HOME);
        await openPage(STEPS);
        await userEvent.fill(document.querySelector('textarea')!, 'Fever');
        if (asks) {
            await userEvent.click(button('voice.start'));
            await userEvent.click(button('voice.stop'));
            await userEvent.click(button('pay.practice_paid'));
            await expect.element(button('pay.unsent_send')).toBeVisible();
            // The window has come to its place.
            await wait(250);
        }
        asked.length = 0;
        gate = new Promise((done) => {
            letGo = done;
        });
    };
    const pressed = async (
        key: string,
        how: How,
        gaps: number[],
        next = () => placeOf(key),
    ) => {
        const element = button(key).element() as HTMLElement;
        element.scrollIntoView({ block: 'center' });
        element.focus();
        await drawn();
        const first = placeOf(key);
        const then = next();
        let count = 1;
        let fellOn: Element | null = null;

        // Each in an `act` of its own: React draws what a press has changed at the end of one, so the window goes before the next press.
        act(() => {
            pressAt(how, ...first, count);
        });
        for (const gap of gaps) {
            await act(() => wait(gap));
            count++;
            act(() => {
                fellOn = pressAt(how, ...then, count);
            });
        }

        return fellOn as Element | null;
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

        for (const key of [
            'pay.practice_paid',
            'pay.unsent_send',
            'pay.unsent_without',
        ]) {
            for (const how of ['mouse', 'touch', 'keyboard'] as const) {
                for (const gaps of [
                    [40],
                    [60],
                    [100],
                    [150],
                    [300],
                    [60, 60],
                ]) {
                    const tried = `${width} px, ${key}, ${how}, ${gaps.join(' and ')} ms`;

                    await opened(key !== 'pay.practice_paid');
                    await pressed(key, how, gaps);
                    expect(text(), tried).toContain(word('pay.saving'));
                    expect(text(), tried).not.toContain(word('leave.title'));
                    await answers();
                    await expect.poll(paid, { message: tried }).toBe(1);
                    await answers();
                    expect(paid(), tried).toBe(1);
                }
            }
        }

        // Another button of the window. While it can still be seen nobody knows which one was meant, so nothing is paid. Once it is
        // gone, the second press falls on nothing and does nothing: the first one stands.
        for (const [key, other, isSeen] of [
            ['pay.unsent_send', 'pay.unsent_without', true],
            ['pay.unsent_send', 'pay.unsent_back', true],
            ['pay.unsent_without', 'pay.unsent_send', true],
            ['pay.unsent_send', 'pay.unsent_without', false],
            ['pay.unsent_send', 'pay.unsent_back', false],
            ['pay.unsent_without', 'pay.unsent_send', false],
        ] as const) {
            const tried = `${width} px, ${key}, then ${other}, window ${isSeen ? 'seen' : 'gone'}`;

            await opened(true);
            const atOnceAgain = isSeen ? windowsTakeTime() : () => {};
            const fellOn = await pressed(
                key,
                'mouse',
                [isSeen ? 40 : 200],
                () => placeOf(other),
            );
            const theWindow = fellOn?.closest('[role="alertdialog"]') ?? null;
            atOnceAgain();

            // Else this case says nothing about what it is called.
            if (isSeen) {
                expect(theWindow, tried).not.toBeNull();
                expect(fellOn?.closest('button')?.textContent, tried).toBe(
                    word(other),
                );
            } else {
                expect(theWindow, tried).toBeNull();
            }

            if (!isSeen) {
                expect(text(), tried).toContain(word('pay.saving'));
                expect(text(), tried).not.toContain(word('pay.stopped'));
                await answers();
                await expect.poll(paid, { message: tried }).toBe(1);
                await answers();
                expect(paid(), tried).toBe(1);

                continue;
            }

            await expect
                .poll(text, { message: tried })
                .toContain(word('pay.stopped'));
            await answers();
            await answers();
            expect(paid(), tried).toBe(0);
            // The recording is thrown away with the page. Its question may stand where the last press was, and nobody answers that fast.
            await wait(500);
            act(() => router.visit(HOME));
            await userEvent.click(button('leave.go'));
            await expect.poll(() => window.location.pathname).toBe(HOME);
        }
    }
}, 280_000);
