// The page that waits for a doctor (plan-WP-12 decisions 35 and 38 to 40): it asks again by itself, says when it got no answer, and says
// before the button what comes back.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { InstantWaitPage } from '@/types/queue-pages';
import { waitPage } from './test-fixtures';
import InstantWait from './wait';

const live = vi.hoisted(() => ({ news: () => {} }));
vi.mock('@/kit/queue/live', () => ({
    LiveBooking: ({ onNews }: { onNews: () => void }) => {
        live.news = onNews;

        return null;
    },
}));

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
// oxlint-disable-next-line typescript/unbound-method
const leave = vi.mocked(router.visit);
const t = (key: string, values = {}) => w('en', `queue.${key}`, values);
const show = (over: Partial<InstantWaitPage> = {}) =>
    renderKit(<InstantWait {...waitPage} {...over} />);
const pass = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const asked = () => reload.mock.calls.at(-1)![0] as VisitOptions;
const answered = () =>
    act(() => {
        const options = asked();
        options.onSuccess?.({} as never);
        options.onFinish?.({} as never);
    });

beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    reload.mockReset();
    leave.mockReset();
    signedIn({}, '/app/people/p1/bookings/b1/queue');
});
afterEach(() => vi.useRealTimers());

describe('waiting for a doctor', () => {
    it('says the place, the minutes and until when the money is safe', async () => {
        const { container } = show();

        expect(
            screen.getByText(t('wait.ahead', { count: 2 })),
        ).toBeInTheDocument();
        expect(
            screen.getByText(t('wait.minutes', { minutes: 16 })),
        ).toBeInTheDocument();
        expect(screen.getByText(/If no doctor comes by/)).toBeInTheDocument();
        vi.useRealTimers();
        await expectNoAxeViolations(container);
    });

    it('asks every ten seconds for its own parts, one question at a time', async () => {
        show();
        await pass(9_000);
        expect(reload).not.toHaveBeenCalled();
        await pass(1_500);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(asked().only).toContain('state');
        await pass(30_000);
        expect(reload).toHaveBeenCalledTimes(1);
        answered();
        await pass(10_000);
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('asks at once at a word of the live line, and once more when it came during a question', async () => {
        show();
        await pass(100);
        act(() => live.news());
        expect(reload).toHaveBeenCalledTimes(1);
        act(() => live.news());
        expect(reload).toHaveBeenCalledTimes(1);
        answered();
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('keeps the place on the page and says so when no answer comes', async () => {
        show();
        await pass(10_500);
        act(() => {
            asked().onNetworkError?.(new Error('dead') as never);
            asked().onFinish?.({} as never);
        });

        expect(screen.getByText(t('wait.lost'))).toBeInTheDocument();
        expect(
            screen.getByText(t('wait.ahead', { count: 2 })),
        ).toBeInTheDocument();
        await pass(10_000);
        answered();
        expect(screen.queryByText(t('wait.lost'))).toBeNull();
    });

    it('shows the doctor with degree and BMDC number, and the call when there is one', () => {
        show({
            state: 'assigned',
            ahead: null,
            waitMinutes: null,
            waitUntil: null,
            doctor: {
                name: 'Dr. Karim',
                degrees: 'MBBS',
                bmdcNumber: 'A-12345',
                photoUrl: null,
            },
            callUrl: '/app/calls/c1',
        });

        expect(screen.getByText('Dr. Karim')).toBeInTheDocument();
        expect(screen.getByText('MBBS')).toBeInTheDocument();
        expect(
            screen.getByText(t('wait.bmdc', { number: 'A-12345' })),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: t('wait.call') }),
        ).toHaveAttribute('href', '/app/calls/c1');
    });

    it('opens the call as a page of its own: only its own answer allows the camera', () => {
        show({ state: 'assigned', callUrl: '/app/calls/c1' });

        // The browser goes there itself; a visit of ours would have stopped it.
        expect(
            fireEvent.click(screen.getByRole('link', { name: t('wait.call') })),
        ).toBe(true);
    });

    it('says to a helper who may not join the call that somebody else has to, and not that the doctor is getting ready', () => {
        show({ state: 'assigned', callClosed: 'You may not join this call.' });

        expect(screen.getByText('You may not join this call.')).toBeVisible();
        expect(screen.queryByText(t('wait.assigned_body'))).toBeNull();
        expect(screen.queryByRole('link', { name: t('wait.call') })).toBeNull();
    });

    it('stops asking when it is over, and leads to the consult', async () => {
        show({ state: 'ended', leave: null, waitUntil: null });
        await pass(60_000);

        expect(reload).not.toHaveBeenCalled();
        expect(
            screen.getByRole('link', { name: t('wait.to_booking') }),
        ).toHaveAttribute('href', '/app/people/p1/bookings/b1');
        expect(
            screen.queryByRole('button', { name: t('leave.open') }),
        ).toBeNull();
    });

    it('says what comes back before leaving, and sends the share that was shown', async () => {
        const user = userEvent.setup({
            advanceTimers: (ms) => vi.advanceTimersByTime(ms),
        });
        show();
        await user.click(screen.getByRole('button', { name: t('leave.open') }));
        const dialog = screen.getByRole('alertdialog');

        expect(within(dialog).getByText(/300/)).toBeInTheDocument();
        expect(leave).not.toHaveBeenCalled();
        await user.click(
            within(dialog).getByRole('button', { name: t('leave.confirm') }),
        );
        expect(leave).toHaveBeenCalledTimes(1);
        expect(leave.mock.calls[0]![0]).toBe(
            '/app/people/p1/bookings/b1/queue',
        );
        expect(leave.mock.calls[0]![1]).toMatchObject({
            method: 'delete',
            data: { share_bp: 10000 },
        });
    });

    it('names whoever paid before somebody else leaves the line for the patient', () => {
        show({
            leave: {
                ...waitPage.leave!,
                paidBy: { who: 'helper', name: 'Karim' },
            },
        });

        expect(screen.getByText(/Karim/)).toHaveTextContent(/300/);
    });
});
