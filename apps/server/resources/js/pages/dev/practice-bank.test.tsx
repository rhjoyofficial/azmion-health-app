// The practice bank page (plan-WP-13 decision 2): the sum, a button for everything a bank can do, one press at a time.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { PracticeBankPage } from '@/types/payment-pages';
import PracticeBank from './practice-bank';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: PracticeBankPage = {
    totalTaka: 1500,
    payBy: '2027-01-15T06:15:00Z',
    buttons: [
        'paid',
        'failed',
        'late',
        'twice',
        'risky',
        'wrong_amount',
        'says_nothing',
    ],
    pressUrl: '/practice-bank/p1',
    backUrl: '/app/payments/p1/wait',
};

afterEach(() => vi.useRealTimers());
beforeEach(() => {
    // The day of the samples: a time alone is a time of today.
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2027-01-15T06:00:00Z'),
    });
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('practice bank, %s', (locale) => {
    it('has words for every button and no axe violation', async () => {
        const { container } = renderKit(<PracticeBank {...props} />, {
            locale,
        });

        expect(screen.getAllByRole('button')).toHaveLength(7);
        expect(container).not.toHaveTextContent('dev.bank');
        await expectNoAxeViolations(container);
    });
});

describe('practice bank', () => {
    it('says the sum and until when the time is kept', () => {
        renderKit(<PracticeBank {...props} />);

        expect(screen.getByText(/1,500৳/)).toHaveTextContent('12:15 pm');
        expect(
            screen.getByRole('link', { name: 'Go back without paying' }),
        ).toHaveAttribute('href', '/app/payments/p1/wait');
    });

    it('sends the button that was pressed, and only one', async () => {
        renderKit(<PracticeBank {...props} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'The payment fails' }),
        );

        expect(post).toHaveBeenCalledOnce();
        expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
            '/practice-bank/p1',
            { button: 'failed' },
        ]);
    });
});
