// Paying in a real browser with the real client of Inertia (plan-WP-13 decisions 5 to 9): the browser goes to the page of the bank
// without a question, "Back" asks the server again before anything can be paid, and an answer that got lost claims nothing. What is counted
// are the payments that went out. Only the server is played.
import { act } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { BOOKING_AT, PAY_AT, payPage } from '@/kit/money/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { PayPage } from '@/types/payment-pages';
import { show } from '../booking/mine-fixtures';
import BookingShow from '../booking/show';
import Pay from './pay';

vi.unmock('@inertiajs/react');

const HOME = '/app';
/** The page of the bank. The browser is stopped at the door, so that the window of this test lives on, as after "Back". */
const BANK = '/the-bank';
const { navigation } = window as unknown as { navigation: EventTarget };
const gone: string[] = [];
const stopAtTheDoor = (event: Event) => {
    const { pathname } = new URL(
        (event as Event & { destination: { url: string } }).destination.url,
    );
    if (pathname === BANK) {
        event.preventDefault();
        gone.push(pathname);
    }
};
const startUrl = window.location.href;
const step = (key: string) => w('en', `booking_steps.${key}`);
const mine = (key: string) => w('en', `payments.pay.${key}`);
const text = () => document.body.textContent;
const heading = () => document.querySelector('h1')?.textContent;
const focused = () =>
    document.activeElement === document.body
        ? ''
        : document.activeElement?.textContent;
const press = (name: string | RegExp) =>
    userEvent.click(browser.getByRole('button', { name }));
const wait = (ms: number) =>
    act(() => new Promise((done) => setTimeout(done, ms)));

beforeEach(() => navigation.addEventListener('navigate', stopAtTheDoor));
afterEach(() => {
    navigation.removeEventListener('navigate', stopAtTheDoor);
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('goes to the bank once, asks again after "Back", and claims nothing about an answer that got lost', async () => {
    let sum: Partial<PayPage> = {};
    let how: 'bank' | 'fails' | 'dies' | 'changed' | 'limited' | 'paid' =
        'bank';
    const asked = playServer(({ method, path }) => {
        if (path === HOME) {
            return { page: serverPage('patient/home', HOME) };
        }
        if (method !== 'GET' && how === 'bank') {
            return { sentTo: BANK };
        }
        if (method !== 'GET' && how === 'fails') {
            return { status: 500, body: '<h1>Server Error</h1>' };
        }
        if (method !== 'GET' && how === 'limited') {
            return {
                status: 429,
                type: 'application/problem+json',
                body: JSON.stringify({ title: 'Try again in 12 minutes.' }),
            };
        }
        if (how === 'paid') {
            return {
                page: serverPage('patient/booking/show', BOOKING_AT, show),
            };
        }

        return {
            after:
                method !== 'GET' && how === 'dies'
                    ? Promise.resolve('dies' as const)
                    : undefined,
            page: {
                ...serverPage('patient/payments/pay', PAY_AT, {
                    ...payPage,
                    ...sum,
                    errors:
                        method !== 'GET' && how === 'changed'
                            ? { total: 'The amount has changed.' }
                            : {},
                }),
                flash:
                    method !== 'GET' && how === 'changed'
                        ? {
                              payment_problem: {
                                  code: 'price_changed',
                                  facts: {},
                              },
                          }
                        : {},
            },
        };
    });
    const paid = () => asked.filter(({ method }) => method === 'POST').length;
    /** What the browser would ask when the page is left now. */
    const asksToLeave = () => {
        const leaving = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(leaving);

        return leaving.defaultPrevented;
    };

    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/payments/pay': Pay,
            'patient/booking/show': BookingShow,
        },
        serverPage('patient/home', HOME),
    );

    for (const width of [360, 1280]) {
        await browser.viewport(width, 780);
        // A new window: at the end of the round before, a payment was still out.
        forgetPayments();
        how = 'bank';
        sum = {};
        await openPage(HOME);
        await openPage(PAY_AT);
        asked.length = 0;
        gone.length = 0;

        // A double press. The browser leaves for the bank, and this page holds nobody back.
        await userEvent.dblClick(browser.getByRole('button', { name: /550৳/ }));
        await expect.poll(() => gone).toEqual([BANK]);
        expect(paid()).toBe(1);
        expect(asksToLeave()).toBe(false);
        expect(text()).toContain(step('pay.opening'));
        expect(text()).not.toContain(step('failed.payment'));

        // The page of the bank is long in coming. The words stay, the button stays shut, and there is a way to ask.
        if (width === 360) {
            await wait(15_500);
            expect(text()).toContain(step('pay.opening'));
            expect(text()).not.toContain(step('failed.payment'));
            await expect
                .element(browser.getByRole('button', { name: /550৳/ }))
                .toHaveAttribute('aria-disabled', 'true');
            await expect
                .element(
                    browser.getByRole('button', { name: step('failed.look') }),
                )
                .toBeEnabled();
            expect(paid()).toBe(1);
        }

        // "Back" from the bank: the browser kept the page alive. It asks the server, which knows of the payment by now.
        sum = { running: 'this', runningUrl: '/app/payments/t1/wait' };
        const before = asked.length;
        act(() => {
            window.dispatchEvent(
                new PageTransitionEvent('pageshow', { persisted: true }),
            );
        });
        await expect.poll(text).toContain(mine('running.title'));
        expect(asked.slice(before)).toEqual([{ method: 'GET', path: PAY_AT }]);
        expect(paid()).toBe(1);
        expect(text()).not.toContain(step('pay.opening'));

        // "Back" from another page of ours: drawn from the history, and asked again as well.
        await openPage(HOME);
        sum = {
            withoutWallet: {
                lines: [{ kind: 'doctor_service', taka: 600 }],
                to_pay_taka: 600,
            },
        };
        window.history.back();
        await expect
            .element(browser.getByRole('button', { name: /600৳/ }))
            .toBeEnabled();
        expect(paid()).toBe(1);

        // The sum changed between the look and the press: shown, with the focus on its words, and not paid by an impatient hand.
        await openPage(HOME);
        sum = {};
        await openPage(PAY_AT);
        asked.length = 0;
        how = 'changed';
        sum = {
            withoutWallet: {
                lines: [{ kind: 'doctor_service', taka: 700 }],
                to_pay_taka: 700,
            },
        };
        await press(/550৳/);
        await expect.poll(focused).toContain('The amount has changed.');
        (
            browser
                .getByRole('button', { name: /700৳/ })
                .element() as HTMLElement
        ).click();
        expect(paid()).toBe(1);
        await drawn();
        const box = document.activeElement!.getBoundingClientRect();
        expect(box.bottom).toBeLessThanOrEqual(window.innerHeight);
        await wait(900);
        how = 'bank';
        await press(/700৳/);
        await expect.poll(() => gone).toEqual([BANK, BANK]);
        expect(paid()).toBe(2);

        // Nobody knows: the server failed, or the line died. "Look" finds out.
        for (how of ['fails', 'dies'] as const) {
            const says = step(
                how === 'dies' ? 'lost.payment' : 'failed.payment',
            );
            await openPage(HOME);
            sum = {};
            await openPage(PAY_AT);
            if (text()?.includes(step('pay.left'))) {
                await press(step('failed.look'));
                await expect.poll(text).not.toContain(step('pay.left'));
            }
            asked.length = 0;
            await press(/550৳/);
            await expect.poll(focused).toContain(says);
            expect(paid()).toBe(1);
            expect(asksToLeave()).toBe(false);
            await press(step('failed.look'));
            await expect.poll(text).toContain(step('failed.not_paid'));
            expect(paid()).toBe(1);
        }

        // Turned away at the door: said once, at the button, and no doubt about a payment.
        how = 'limited';
        await press(/550৳/);
        await expect.poll(focused).toContain('Try again in 12 minutes.');
        expect(text()).not.toContain(step('failed.payment'));

        // The answer got lost, and "Look" finds it paid: the page of the booking, at its top.
        how = 'fails';
        await press(/550৳/);
        await expect.poll(text).toContain(step('failed.payment'));
        how = 'paid';
        await press(step('failed.look'));
        await expect.poll(heading).toBe(w('en', 'booking_mine.show.title'));
        await drawn();
        expect(window.scrollY).toBe(0);
        expect(document.activeElement?.tagName).toBe('H1');
    }
}, 120_000);
