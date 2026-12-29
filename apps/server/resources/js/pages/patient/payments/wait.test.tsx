// The page after the bank (plan-WP-13 decision 10): it says what the server knows, every 3 seconds for 2 minutes and then slowly, and never
// "paid" before the server says it.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import {
    BOOKING_AT,
    PAYMENT_AT,
    PAY_AT,
    STATE_AT,
    waitPage,
} from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { PaymentStateAnswer } from '@/types/payment-pages';
import Wait from './wait';

const word = (key: string) => w('en', `payments.wait.${key}`);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const answer =
    vi.fn<(url: string, options: RequestInit) => Promise<Response>>();
const says = (ends: PaymentStateAnswer['ends'], status = 'pending') =>
    answer.mockImplementation(() =>
        Promise.resolve(Response.json({ status, ends })),
    );
/** A question that gets no answer, until the page itself drops it. */
const hangs = () =>
    answer.mockImplementation(
        (_url, { signal }) =>
            new Promise((_resolve, reject) =>
                signal?.addEventListener('abort', () =>
                    reject(new DOMException('Aborted', 'AbortError')),
                ),
            ),
    );
const looks = (event: 'visibilitychange' | 'online' | 'pageshow') =>
    act(() => {
        (event === 'visibilitychange' ? document : window).dispatchEvent(
            new Event(event),
        );
    });
const pass = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', answer);
    answer.mockReset();
    reload.mockReset();
    signedIn({}, '/app/payments/t1/wait');
    says('asking');
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

/** What the page says; the frame around it has an empty line of its own. */
const answerLine = () =>
    screen.getByRole('heading', { level: 2 }).closest('[role="status"]');

describe('while the bank has not answered', () => {
    it('says that we ask, and asks not to pay again', async () => {
        renderKit(<Wait {...waitPage} />);

        expect(answerLine()).toHaveTextContent(word('asking'));
        expect(answerLine()).toHaveTextContent('not pay again');
        expect(document.body).not.toHaveTextContent(word('paid'));
        expect(screen.queryByRole('link', { name: word('again') })).toBeNull();
        vi.useRealTimers();
        await expectNoAxeViolations();
    });

    it('asks every 3 seconds for 2 minutes, says then that it will tell, and goes on slowly', async () => {
        renderKit(<Wait {...waitPage} />);
        await pass(2_900);
        expect(answer).not.toHaveBeenCalled();
        await pass(200);
        expect(answer).toHaveBeenCalledTimes(1);
        await pass(116_000);
        expect(answer.mock.calls.length).toBeGreaterThan(35);
        expect(document.body).not.toHaveTextContent(word('late'));
        await pass(5_000);
        expect(answerLine()).toHaveTextContent(word('late'));
        expect(answerLine()).toHaveTextContent('We will tell you');

        const before = answer.mock.calls.length;
        await pass(60_000);
        expect(answer.mock.calls.length - before).toBeLessThanOrEqual(4);
        expect(answer.mock.calls.length).toBeGreaterThan(before);
        // Whoever forgets the page open asks no more after half an hour.
        await pass(30 * 60_000);
        const later = answer.mock.calls.length;
        await pass(10 * 60_000);
        expect(answer).toHaveBeenCalledTimes(later);
    });

    it('asks as a page and not as a person: the session does not live from it', async () => {
        renderKit(<Wait {...waitPage} />);
        await pass(3_000);

        const [url, options] = answer.mock.lastCall as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe(STATE_AT);
        expect(options).toMatchObject({
            method: 'GET',
            headers: { 'X-Dorodi-Poll': '1' },
        });
    });

    it('never asks twice at once, and not while nobody looks', async () => {
        let letGo: (response: Response) => void = () => {};
        answer.mockImplementation(
            () => new Promise((resolve) => (letGo = resolve)),
        );
        renderKit(<Wait {...waitPage} />);
        await pass(12_000);
        expect(answer).toHaveBeenCalledTimes(1);

        const hidden = vi
            .spyOn(document, 'visibilityState', 'get')
            .mockReturnValue('hidden');
        letGo(Response.json({ status: 'pending', ends: 'asking' }));
        await pass(30_000);
        expect(answer).toHaveBeenCalledTimes(1);

        hidden.mockReturnValue('visible');
        act(() => {
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await pass(0);
        expect(answer).toHaveBeenCalledTimes(2);
        hidden.mockRestore();
    });

    it('says when the line is dead, and goes on', async () => {
        answer.mockRejectedValue(new TypeError('offline'));
        renderKit(<Wait {...waitPage} />);
        await pass(3_100);
        expect(screen.getByText(word('no_answer'))).toBeVisible();
        expect(answerLine()).toHaveTextContent(word('asking'));

        says('asking');
        await pass(3_100);
        expect(screen.queryByText(word('no_answer'))).toBeNull();
    });

    it('waits ten seconds for an answer, says that none came, and asks again', async () => {
        hangs();
        renderKit(<Wait {...waitPage} />);
        await pass(3_000);
        await pass(9_900);
        expect(answer).toHaveBeenCalledTimes(1);
        expect(screen.queryByText(word('no_answer'))).toBeNull();

        await pass(200);
        expect(screen.getByText(word('no_answer'))).toBeVisible();
        await pass(3_000);
        expect(answer).toHaveBeenCalledTimes(2);

        says('paid', 'paid');
        await pass(14_000);
        expect(answerLine()).toHaveTextContent(word('paid'));
    });

    it('says after two minutes that it will tell, also while every question hangs', async () => {
        hangs();
        renderKit(<Wait {...waitPage} />);
        await pass(119_000);
        expect(document.body).not.toHaveTextContent(word('late'));
        // A question went out just before the two minutes, and it still hangs.
        await pass(1_500);
        expect(answerLine()).toHaveTextContent(word('late'));
    });

    it.each(['visibilitychange', 'online', 'pageshow'] as const)(
        'drops a question that is still out and asks a new one at once: %s',
        async (event) => {
            hangs();
            renderKit(<Wait {...waitPage} />);
            await pass(4_000);
            expect(answer).toHaveBeenCalledTimes(1);

            says('paid', 'paid');
            looks(event);
            await pass(0);
            expect(answer).toHaveBeenCalledTimes(2);
            expect(answerLine()).toHaveTextContent(word('paid'));
            expect(screen.queryByText(word('no_answer'))).toBeNull();
        },
    );

    it('hears nothing any more of a question that was dropped, also when its answer comes late', async () => {
        const letGo: ((response: Response) => void)[] = [];
        answer.mockImplementation(
            () => new Promise((resolve) => letGo.push(resolve)),
        );
        renderKit(<Wait {...waitPage} />);
        await pass(4_000);
        looks('visibilitychange');
        await pass(0);
        expect(letGo).toHaveLength(2);

        letGo[1]!(Response.json({ status: 'pending', ends: 'asking' }));
        await pass(0);
        letGo[0]!(Response.json({ status: 'failed', ends: 'failed' }));
        await pass(0);
        expect(answerLine()).toHaveTextContent(word('asking'));
        expect(reload).not.toHaveBeenCalled();
        // One question goes on, not two.
        await pass(3_100);
        expect(letGo).toHaveLength(3);
    });

    it('stops asking when the page is left', async () => {
        const view = renderKit(<Wait {...waitPage} />);
        view.unmount();
        await pass(60_000);

        expect(answer).not.toHaveBeenCalled();
    });

    it.each([401, 404])(
        'asks for the page anew after a %i: the login or the right is gone',
        async (status) => {
            answer.mockResolvedValue(new Response('{}', { status }));
            renderKit(<Wait {...waitPage} />);
            await pass(3_100);
            expect(reload).toHaveBeenCalledTimes(1);
            await pass(60_000);
            expect(answer).toHaveBeenCalledTimes(1);

            // The page did not come anew, for the line was dead: whoever looks again gets another try.
            looks('visibilitychange');
            await pass(0);
            expect(reload).toHaveBeenCalledTimes(2);
        },
    );
});

describe('when the server knows', () => {
    it('says "paid" with the answer, and brings the page anew', async () => {
        renderKit(<Wait {...waitPage} />);
        says('paid', 'paid');
        await pass(3_100);

        expect(answerLine()).toHaveTextContent(word('paid'));
        expect(reload).toHaveBeenCalledTimes(1);
        const before = answer.mock.calls.length;
        await pass(60_000);
        expect(answer).toHaveBeenCalledTimes(before);
    });

    it.each([
        ['paid', 'arrived'],
        ['failed', 'did not work'],
        ['held', 'Your time is not kept.'],
        ['wrong_sum', 'it goes back to you by itself'],
        ['unused', 'All of this money goes back to you.'],
        ['over', 'has ended'],
    ] as const)('%s has words of its own', async (ends, says) => {
        renderKit(<Wait {...waitPage} state={{ status: 'closed', ends }} />);

        expect(answerLine()).toHaveTextContent(word(ends));
        expect(answerLine()).toHaveTextContent(says);
        expect(document.body).not.toHaveTextContent(word('asking'));
        expect(
            screen.getByRole('link', { name: word('money') }),
        ).toHaveAttribute('href', PAYMENT_AT);
        vi.useRealTimers();
        await expectNoAxeViolations();
    });

    it.each(['en', 'bn'] as const)(
        'another sum: pay again, and nothing that speaks against it (%s)',
        (locale) => {
            renderKit(
                <Wait
                    {...waitPage}
                    state={{ status: 'on_hold', ends: 'wrong_sum' }}
                    payAgainUrl={PAY_AT}
                />,
                { locale },
            );

            expect(
                screen.getByRole('link', {
                    name: w(locale, 'payments.wait.again'),
                }),
            ).toHaveAttribute('href', PAY_AT);
            expect(answerLine()).not.toHaveTextContent(
                /24|২৪|not pay again|দেবেন না/,
            );
        },
    );

    it('a payment that failed may still turn out to be paid', async () => {
        renderKit(
            <Wait
                {...waitPage}
                state={{ status: 'failed', ends: 'failed' }}
                payAgainUrl={PAY_AT}
            />,
        );
        expect(
            screen.getByRole('link', { name: word('again') }),
        ).toHaveAttribute('href', PAY_AT);
        says('paid', 'paid');
        await pass(16_000);

        expect(answerLine()).toHaveTextContent(word('paid'));
        // The address of the old state goes at once, also before the page came anew.
        expect(screen.queryByRole('link', { name: word('again') })).toBeNull();
    });

    it('leads to no booking that this login may not see', () => {
        const view = renderKit(<Wait {...waitPage} />);
        const name = w('en', 'payments.open_booking');
        expect(screen.getByRole('link', { name })).toHaveAttribute(
            'href',
            BOOKING_AT,
        );
        view.rerender(<Wait {...waitPage} bookingUrl={null} />);
        expect(screen.queryByRole('link', { name })).toBeNull();
    });
});
