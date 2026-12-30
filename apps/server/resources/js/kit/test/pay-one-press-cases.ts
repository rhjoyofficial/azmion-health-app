// One press is one answer (WALK-W12A-5, 1 and 2). A press of Enter or Space never answers the question that it opened itself, not with its
// second half and not while the key is held; whoever presses Tab in between has decided. And two buttons of one window, closer and
// faster than anybody decides, pay nothing. The keys are those of the browser: Enter presses when it goes down and repeats, Space when
// it is let go.
//
// The cases stand here, the files pay-one-press-*.browser.test.tsx run them: every wait in them is real, and one file for all of them
// ran longer than its limit on a busy PC. Each file starts the app once and calls vi.unmock('@inertiajs/react') itself.
import { router } from '@inertiajs/react';
import { act } from '@testing-library/react';
import { createElement } from 'react';
import {
    afterAll,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { playMicrophone } from '@/kit/booking/played-microphone';
import {
    PAGE as STEPS,
    PAY,
    consentStep,
    stepsPage,
} from '@/kit/booking/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { Asked } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import { show } from '@/pages/patient/booking/mine-fixtures';
import BookingShow from '@/pages/patient/booking/show';
import BookingSteps from '@/pages/patient/booking/steps';

const HOME = '/app';
/** For one case, with room for a busy PC: alone it takes about ten seconds. */
const LIMIT = 60_000;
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
/** So often a held key repeats. 2500 were over in 560 ms on a quick machine. */
const REPEATS = 5000;
/** Held, as a keyboard repeats it, and not let go. In one call: the driver lets a key go before it presses it in the next one. */
const hold = async (key: Key) => {
    const began = performance.now();

    await act(() =>
        userEvent.keyboard(keys[key][0].replace('>', `>${REPEATS}`)),
    );
    const took = performance.now() - began;

    if (took <= 600) {
        // A key that stays down would hang every case after this one.
        await up(key);
    }
    // Longer than the time in which a second press counts as the same one.
    expect(took).toBeGreaterThan(600);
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

let letGo = () => {};
let gate: Promise<void> | undefined;
let asked: Asked[] = [];
/** What is written does not arrive: the page keeps it, and the button is ready again. */
let fails = false;

const paid = () => asked.filter(({ path }) => path === PAY).length;
const answers = async () => {
    gate = undefined;
    letGo();
    await wait(60);
};

/** A recording that is not sent, typed words unless `isSaved`, "Pay" has the focus, and the line is slow from here. */
async function opened(isSaved = false) {
    await openPage(HOME);
    await openPage(STEPS);
    if (!isSaved) {
        await userEvent.fill(document.querySelector('textarea')!, 'Fever');
    }
    await userEvent.click(button('voice.start'));
    await userEvent.click(button('voice.stop'));
    // The next press is no second half of these.
    await wait(550);
    focusOn('pay.go');
    asked.length = 0;
    gate = new Promise((done) => {
        letGo = done;
    });
}

/** The question, asked a while ago. */
async function askedFor(isSaved = false) {
    await opened(isSaved);
    await press('Enter');
    await expect.element(button('pay.unsent_send')).toBeVisible();
    await wait(550);
}

async function stillAsks(tried: string) {
    await wait(300);
    expect(question()?.textContent, tried).toContain(word('pay.unsent_title'));
    expect(asked, tried).toHaveLength(0);
}

async function leave() {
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
}

/** The app of the file, and the width of its cases. */
function useApp(width: number) {
    beforeAll(async () => {
        playMicrophone();
        asked = playServer(({ method, path }) => ({
            after: method === 'GET' && path !== PAY ? undefined : gate,
            ...(fails && method !== 'GET'
                ? { status: 500, body: '<h1>Server Error</h1>' }
                : {}),
            page:
                fails && method !== 'GET'
                    ? undefined
                    : path === PAY
                      ? serverPage('patient/booking/show', STEPS, show)
                      : path === HOME
                        ? serverPage('patient/home', HOME)
                        : serverPage('patient/booking/steps', STEPS, {
                              ...stepsPage,
                              consent: {
                                  ...consentStep,
                                  state: 'given',
                                  giveUrl: null,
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
                                                    answer: 'Fever',
                                                },
                                            ],
                                        },
                                    }),
                          }),
        }));
        await startApp(
            {
                'patient/home': () =>
                    createElement('h1', null, 'The home page'),
                'patient/booking/steps': BookingSteps,
                'patient/booking/show': BookingShow,
            },
            serverPage('patient/home', HOME),
        );
    }, LIMIT);

    beforeEach(async () => {
        fails = false;
        await browser.viewport(width, width === 360 ? 780 : 900);
    });

    afterAll(() => {
        vi.unstubAllGlobals();
        window.sessionStorage.clear();
        window.history.replaceState(null, '', startUrl);
    });
}

/** The question is opened with this key. */
export function casesOfTheKey(width: number, key: Key) {
    describe(`${width} px, ${key}`, () => {
        useApp(width);

        it.each([40, 300])(
            'twice, %i ms: it still asks',
            async (ms) => {
                await opened();
                await press(key);
                await wait(ms);
                await press(key);
                await stillAsks('twice');
                await leave();
            },
            LIMIT,
        );

        it(
            'held, and pressed and then held: it still asks; pressed later: a decision',
            async () => {
                await opened();
                await hold(key);
                // Enter opened it, Space opens it now.
                await up(key);
                await stillAsks('held');

                // A second press that began at once and is held for long.
                await wait(550);
                await userEvent.click(button('pay.unsent_back'));
                await wait(550);
                focusOn('pay.go');
                await press(key);
                await wait(100);
                await hold(key);
                await up(key);
                await stillAsks('pressed, then held');

                // Let go, and pressed after the time: a decision.
                await wait(550);
                focusOn('pay.unsent_send');
                await press(key);
                expect(text(), 'later').toContain(word('pay.saving'));
                for (let step = 0; step < 4; step++) {
                    await answers();
                }
                await expect.poll(paid).toBe(1);
            },
            LIMIT,
        );

        it(
            'Tab in between: a decision, however fast',
            async () => {
                await opened();
                await press(key);
                await act(() => userEvent.keyboard('{Tab}'));
                expect(document.activeElement?.textContent).toBe(
                    word('pay.unsent_without'),
                );
                await press(key);
                expect(text()).toContain(word('pay.saving'));
                await answers();
                await expect.poll(paid).toBe(1);
            },
            LIMIT,
        );

        it(
            'Escape in between: "Pay" asks again',
            async () => {
                await opened();
                await press(key);
                await act(() => userEvent.keyboard('{Escape}'));
                await expect.poll(question).toBeNull();
                focusOn('pay.go');
                await press(key);
                await stillAsks('Escape');
                await leave();
            },
            LIMIT,
        );

        it(
            'a press of the mouse opened it: it still asks',
            async () => {
                await opened();
                const box = button('pay.go').element().getBoundingClientRect();
                act(() =>
                    clickAt([
                        box.left + box.width / 2,
                        box.top + box.height / 2,
                    ]),
                );
                await press(key);
                await stillAsks('mouse');
                await leave();
            },
            LIMIT,
        );
    });
}

/** The question stands for a while, and is answered with a held key or with two presses at once. */
export function casesOfTheWindow(width: number) {
    describe(`${width} px, in the window`, () => {
        useApp(width);

        it(
            'held on "without": it presses nothing behind the window',
            async () => {
                await askedFor();
                focusOn('pay.unsent_without');
                await hold('Enter');
                expect(text()).toContain(word('pay.saving'));
                expect(question()).toBeNull();
                await up('Enter');
                await answers();
                await expect.poll(paid).toBe(1);
            },
            LIMIT,
        );

        it(
            'held on "back": it presses nothing behind the window',
            async () => {
                await askedFor();
                focusOn('pay.unsent_back');
                await hold('Enter');
                await up('Enter');
                await wait(300);
                expect(question()).toBeNull();
                expect(asked).toHaveLength(0);
                await leave();
            },
            LIMIT,
        );

        it.each([
            ['pay.unsent_without', 'pay.unsent_back', 40],
            ['pay.unsent_without', 'pay.unsent_back', 90],
            ['pay.unsent_send', 'pay.unsent_without', 40],
            ['pay.unsent_send', 'pay.unsent_without', 90],
        ] as const)(
            '%s and %s, %i ms: nothing is paid',
            async (first, second, ms) => {
                await askedFor();
                await pressEdges(first, second, ms);
                await expect.poll(text).toContain(word('pay.stopped'));
                const before = asked.length;
                await answers();
                await answers();
                await wait(200);
                expect(paid()).toBe(0);
                expect(asked).toHaveLength(before);
                expect(text()).toContain(word('pay.stopped'));
                await leave();
            },
            LIMIT,
        );

        // "Go back" was meant, or "Pay without it"?
        it(
            'the other way round, "back", then "without": nothing is paid',
            async () => {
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
                expect(asked).toHaveLength(0);
                await leave();
            },
            LIMIT,
        );

        // Nobody can take it back, and no sentence says so.
        it(
            'nothing to save, so it is out at once',
            async () => {
                await askedFor(true);
                await pressEdges('pay.unsent_without', 'pay.unsent_back', 40);
                expect(paid()).toBe(1);
                expect(text()).toContain(word('pay.opening'));
                expect(text()).not.toContain(word('pay.stopped'));
                await answers();
                await expect.poll(text).not.toContain(word('pay.opening'));
                expect(paid()).toBe(1);
            },
            LIMIT,
        );
    });
}

const middleOf = (key: string): readonly [number, number] => {
    const box = button(key).element().getBoundingClientRect();

    return [box.left + box.width / 2, box.top + box.height / 2];
};
const pointerAt = (type: string, [x, y]: readonly [number, number]) =>
    document.elementFromPoint(x, y)?.dispatchEvent(
        new PointerEvent(type, {
            bubbles: true,
            cancelable: true,
            composed: true,
            clientX: x,
            clientY: y,
            pointerType: 'touch',
        }),
    );

/** A finger, or a key on the button that has the focus. */
async function pressBusy(
    how: 'finger' | Key,
    times: 'once' | 'twice' | 'held',
) {
    const place = middleOf('pay.go');

    for (let count = times === 'twice' ? 2 : 1; count > 0; count--) {
        if (how === 'finger') {
            pointerAt('pointerdown', place);
            await wait(times === 'held' ? 700 : 40);
            pointerAt('pointerup', place);
            act(() => clickAt(place));
        } else if (times === 'held') {
            await hold(how);
            await up(how);
        } else {
            await press(how);
        }

        await wait(100);
    }
}

/** While the wish of a press lives, "Pay" is busy. Whoever presses it then has not changed their mind: a press on it is none. */
export function casesOfTheBusyButton(width: number) {
    describe(`${width} px, the busy button`, () => {
        useApp(width);

        /** The page saves, and the press that began it is long over. */
        const saving = async (by: 'pay.go' | 'pay.unsent_without') => {
            if (by === 'pay.go') {
                await openPage(HOME);
                await openPage(STEPS);
                await userEvent.fill(
                    document.querySelector('textarea')!,
                    'Fever',
                );
                asked.length = 0;
                gate = new Promise((done) => {
                    letGo = done;
                });
            } else {
                await askedFor();
            }

            focusOn(by);
            await press('Enter');
            await expect.poll(question).toBeNull();
            await wait(550);
            focusOn('pay.go');
            expect(text()).toContain(word('pay.saving'));
            expect(button('pay.go').element()).toHaveAttribute(
                'aria-disabled',
                'true',
            );
        };

        it.each(
            (['pay.go', 'pay.unsent_without'] as const).flatMap((by) =>
                (['finger', 'Enter', 'Space'] as const).flatMap((how) =>
                    (['once', 'twice', 'held'] as const).map(
                        (times) => [by, how, times] as const,
                    ),
                ),
            ),
        )(
            'the wish of %s, then %s %s: it goes on, and pays once',
            async (by, how, times) => {
                await saving(by);
                await pressBusy(how, times);
                expect(text()).toContain(word('pay.saving'));
                expect(text()).not.toContain(word('pay.stopped'));
                expect(paid()).toBe(0);

                // The next page is on its way, and the button is as busy.
                const second = new Promise<void>((done) => {
                    const first = letGo;
                    letGo = done;
                    first();
                });
                gate = second;
                await expect.poll(paid).toBe(1);
                expect(text()).toContain(word('pay.opening'));
                await pressBusy(how, times);
                expect(text()).toContain(word('pay.opening'));
                await answers();
                await expect.poll(text).not.toContain(word('pay.opening'));
                expect(paid()).toBe(1);
            },
            LIMIT,
        );

        it.each(['finger', 'Enter', 'Space'] as const)(
            '%s goes down on it, and it is ready before it is let go: nothing is pressed',
            async (how) => {
                fails = true;
                await saving('pay.unsent_without');
                const place = middleOf('pay.go');
                // One call for a key: the driver lets it go between two calls. It goes out with `then`.
                const pressed =
                    how === 'finger'
                        ? pointerAt('pointerdown', place)
                        : userEvent
                              .keyboard(
                                  how === 'Enter'
                                      ? `{Enter>${REPEATS}/}`
                                      : `{ >${REPEATS}/}`,
                              )
                              .then(() => true);
                await wait(100);
                await answers();
                await expect.poll(text).toContain(word('pay.form_not_saved'));
                expect(button('pay.go').element()).not.toHaveAttribute(
                    'aria-disabled',
                );
                focusOn('pay.go');
                await act(async () => {
                    await pressed;
                });
                if (how === 'finger') {
                    act(() => clickAt(middleOf('pay.go')));
                }
                await wait(300);
                expect(asked).toHaveLength(1);
                expect(question()).toBeNull();
                expect(text()).toContain(word('pay.form_not_saved'));

                // Only that press was none.
                await wait(550);
                focusOn('pay.go');
                await press('Enter');
                await expect.poll(question).not.toBeNull();
                await leave();
            },
            LIMIT,
        );
    });
}
