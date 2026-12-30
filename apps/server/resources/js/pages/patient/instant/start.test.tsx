// "A doctor now", the way in (plan-WP-12 decisions 34 to 37 and 40): 999 first, one next step, and no button for what cannot be bought.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { InstantStartPage } from '@/types/queue-pages';
import InstantStart from './start';
import { startPage } from './test-fixtures';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const t = (key: string, values = {}) => w('en', `queue.start.${key}`, values);
const show = (over: Partial<InstantStartPage> = {}) =>
    renderKit(<InstantStart {...startPage} {...over} />);
const buy = () => screen.queryByRole('button', { name: /Go on and pay/ });

beforeEach(() => {
    post.mockReset();
    signedIn({}, '/app/people/p1/instant');
});

describe('a doctor now: the way in', () => {
    it('says the minutes and sends the price that was shown, once', async () => {
        const { container } = show();

        expect(
            screen.getByText(t('open_body', { minutes: 16 })),
        ).toBeInTheDocument();
        await userEvent.click(screen.getByRole('radio', { name: /250/ }));
        await userEvent.click(buy()!);
        await userEvent.click(buy()!);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            '/app/people/p1/instant',
            {
                mode: 'audio',
                fee_shown_taka: 250,
                danger_check_id: 'd1',
                urgent: false,
            },
        ]);
        await expectNoAxeViolations(container);
    });

    it.each(['busy', 'no_doctor', 'closed'] as const)(
        'sells nothing while it is %s, and shows the way to a booked time',
        (state) => {
            show({ state, joinUrl: null });

            expect(buy()).toBeNull();
            expect(screen.queryByRole('radio')).toBeNull();
            expect(
                screen.getByRole('link', { name: t('to_book') }),
            ).toHaveAttribute('href', '/app/people/p1/book');
        },
    );

    it('asks the danger questions before anything can be bought', () => {
        show({
            dangerUrl: '/app/people/p1/book?to=instant',
            dangerCheckId: null,
            joinUrl: null,
        });

        expect(buy()).toBeNull();
        expect(screen.getByRole('link', { name: t('danger') })).toHaveAttribute(
            'href',
            '/app/people/p1/book?to=instant',
        );
    });

    it('leads whoever has a place to it, also while the desk is closed', () => {
        show({
            state: 'closed',
            runningUrl: '/app/people/p1/bookings/b1/queue',
            joinUrl: null,
        });

        expect(buy()).toBeNull();
        expect(
            screen.getByRole('link', { name: t('running') }),
        ).toHaveAttribute('href', '/app/people/p1/bookings/b1/queue');
    });

    it('puts 999 above the offer for somebody who ticked a sign', async () => {
        show({ isUrgent: true });

        const call = screen
            .getAllByRole('link')
            .find((link) => link.getAttribute('href') === 'tel:999')!;
        expect(
            call.compareDocumentPosition(buy()!) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(screen.getByText(t('urgent_title'))).toBeInTheDocument();
        await userEvent.click(buy()!);
        expect(post.mock.calls[0]![1]).toMatchObject({ urgent: true });
    });

    it.each([
        [429, 'failed_limit'],
        [500, 'failed_server'],
        [null, 'failed_line'],
    ])('never ends in silence: %s', async (status, word) => {
        show();
        await userEvent.click(buy()!);
        const options = post.mock.calls[0]![2] as VisitOptions;
        act(() => {
            if (status === null) {
                options.onNetworkError?.(new Error('dead') as never);
            } else {
                options.onHttpException?.({ status, headers: {} } as never);
            }
            options.onFinish?.({} as never);
        });

        expect(screen.getByText(t(word))).toBeInTheDocument();
        expect(buy()).toBeEnabled();
    });
});
