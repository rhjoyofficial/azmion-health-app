// "Pay" is pressed again while its payment is on its way, while the page of the bank opens, and while nobody knows what became of it: with a
// finger, Enter and Space, once, twice and held. One payment goes out, and no press on the busy button is taken for a "Stop". The button is
// the real one of the kit, and only the server is played.
import { act } from '@testing-library/react';
import {
    afterAll,
    beforeAll,
    beforeEach,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { PAY_AT, payPage } from '@/kit/money/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { Asked } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import Pay from './pay';

vi.unmock('@inertiajs/react');

const HOME = '/app';
/** The browser is stopped at the door of the bank, so this window lives on. */
const BANK = '/the-bank';
const { navigation } = window as unknown as { navigation: EventTarget };
const stopAtTheDoor = (event: Event) => {
    const { destination } = event as Event & { destination: { url: string } };

    if (new URL(destination.url).pathname === BANK) {
        event.preventDefault();
    }
};
const startUrl = window.location.href;
const step = (key: string) => w('en', `booking_steps.${key}`);
const text = () => document.body.textContent;
const wait = (ms: number) =>
    act(() => new Promise((done) => setTimeout(done, ms)));
const question = () => document.querySelector('[role="alertdialog"]');
const pay = () =>
    browser
        .getByRole('button', { name: /550৳ instead|^Pay 550৳/ })
        .element() as HTMLElement;

let asked: Asked[] = [];
let isAnother = false;
let answersWith: 'bank' | 'dies' = 'bank';
let letGo = () => {};
let gate: Promise<void> | undefined;

const paid = () => asked.filter(({ method }) => method === 'POST').length;

const HOWS = ['finger', 'Enter', 'Space'] as const;
const TIMES = ['once', 'twice', 'held'] as const;
const KEYS = { Enter: 'Enter', Space: ' ' } as const;

function send(type: string, [x, y]: readonly [number, number], detail = 0) {
    document.elementFromPoint(x, y)?.dispatchEvent(
        new PointerEvent(type, {
            bubbles: true,
            cancelable: true,
            composed: true,
            clientX: x,
            clientY: y,
            detail,
            pointerType: 'touch',
        }),
    );
}

async function pressAgain(
    how: (typeof HOWS)[number],
    times: (typeof TIMES)[number],
) {
    const element = pay();
    element.scrollIntoView({ block: 'center' });
    element.focus({ preventScroll: true });
    const box = element.getBoundingClientRect();
    const place = [box.left + box.width / 2, box.top + box.height / 2] as const;

    for (let count = times === 'twice' ? 2 : 1; count > 0; count--) {
        if (how === 'finger') {
            send('pointerdown', place);
            await wait(times === 'held' ? 700 : 40);
            send('pointerup', place);
            act(() => send('click', place, 1));
        } else {
            const key = KEYS[how];
            await act(() =>
                userEvent.keyboard(
                    times === 'held' ? `{${key}>2500/}` : `{${key}}`,
                ),
            );
        }

        await wait(100);
    }
}

beforeAll(async () => {
    navigation.addEventListener('navigate', stopAtTheDoor);
    asked = playServer(({ method, path }) => {
        if (method === 'POST') {
            const after = gate?.then(() =>
                answersWith === 'dies' ? ('dies' as const) : undefined,
            );

            return { after, sentTo: BANK };
        }

        return {
            page:
                path === HOME
                    ? serverPage('patient/home', HOME)
                    : serverPage('patient/payments/pay', PAY_AT, {
                          ...payPage,
                          isPaidByAnother: isAnother,
                      }),
        };
    });
    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/payments/pay': Pay,
        },
        serverPage('patient/home', HOME),
    );
}, 60_000);

beforeEach(() => browser.viewport(360, 780));

afterAll(() => {
    navigation.removeEventListener('navigate', stopAtTheDoor);
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it.each(
    (['Pay', 'the question'] as const).flatMap((by) =>
        HOWS.flatMap((how) => TIMES.map((times) => [by, how, times] as const)),
    ),
)(
    'the wish of %s, then %s %s: one payment, on its way, at the bank and in doubt',
    async (by, how, times) => {
        for (answersWith of ['bank', 'dies'] as const) {
            forgetPayments();
            isAnother = by === 'the question';
            gate = new Promise((done) => {
                letGo = done;
            });
            await openPage(HOME);
            await openPage(PAY_AT);
            asked.length = 0;
            await userEvent.click(pay());

            if (isAnother) {
                await expect.poll(question).not.toBeNull();
                await wait(550);
                await userEvent.click(
                    browser.getByRole('button', {
                        name: 'Pay 550৳',
                        exact: true,
                    }),
                );
                await expect.poll(question).toBeNull();
            }

            await expect.poll(paid).toBe(1);
            await wait(550);
            expect(text()).toContain(step('pay.paying'));
            await pressAgain(how, times);
            expect(text()).toContain(step('pay.paying'));

            letGo();
            await wait(60);
            const says = step(
                answersWith === 'bank' ? 'pay.opening' : 'lost.payment',
            );
            await expect.poll(text).toContain(says);
            await wait(550);
            await pressAgain(how, times);
            expect(text()).toContain(says);
            expect(text()).not.toContain(step('pay.stopped'));
            expect(question()).toBeNull();
            expect(asked).toHaveLength(1);
        }
    },
    60_000,
);
