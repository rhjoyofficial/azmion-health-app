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

/** What a browser makes of a press. A finger counts from one again each time, a key has no place. */
function pressAt(how: How, x: number, y: number, count: number) {
    const target =
        how === 'keyboard'
            ? document.activeElement
            : document.elementFromPoint(x, y);

    if (target === null || target.matches(':disabled')) {
        return;
    }

    target.dispatchEvent(
        new PointerEvent('click', {
            bubbles: true,
            cancelable: true,
            composed: true,
            clientX: how === 'keyboard' ? 0 : x,
            clientY: how === 'keyboard' ? 0 : y,
            detail: how === 'mouse' ? count : how === 'touch' ? 1 : 0,
            pointerType: how === 'keyboard' ? '' : how,
        }),
    );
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
    /** Typed words, a recording when the question has to come, and the line is slow from here. */
    const opened = async (asks: boolean) => {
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

        await act(async () => {
            pressAt(how, ...first, count);
            for (const gap of gaps) {
                await wait(gap);
                count++;
                pressAt(how, ...then, count);
            }
        });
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

        // Another button of the window that goes away: whoever changes their mind is not paid for.
        for (const [key, other] of [
            ['pay.unsent_send', 'pay.unsent_without'],
            ['pay.unsent_send', 'pay.unsent_back'],
            ['pay.unsent_without', 'pay.unsent_send'],
        ]) {
            const tried = `${width} px, ${key}, then ${other}`;

            await opened(true);
            await pressed(key, 'mouse', [40], () => placeOf(other));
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
