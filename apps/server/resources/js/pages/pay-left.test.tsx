// A payment that is left before its answer is remembered on two pages of two areas, the one with the sum and the one of the steps. So this
// test stands at the root of `pages/`, where every word is loaded (kit/test/area-words.ts).
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it } from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { consentStep, stepsPage } from '@/kit/booking/test-fixtures';
import { visit, visitEnds } from '@/kit/booking/visits';
import { PAY_AT, payPage } from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import BookingSteps from './patient/booking/steps';
import Pay from './patient/payments/pay';

const left = w('en', 'booking_steps.pay.left');

beforeEach(() => {
    visit.mockReset();
    signedIn({}, PAY_AT);
});
afterEach(forgetPayments);

it('is remembered when the page is left before the answer: here and on the page of the steps', async () => {
    const user = userEvent.setup();
    const first = renderKit(<Pay {...payPage} />);

    await user.click(
        screen.getByRole('button', {
            name: w('en', 'payments.pay.button', { taka: '550৳' }),
        }),
    );
    first.unmount();
    visitEnds();

    const again = renderKit(<Pay {...payPage} />);
    expect(screen.getAllByText(left)).toHaveLength(2);
    await expectNoAxeViolations();
    again.unmount();

    const steps = renderKit(
        <BookingSteps
            {...stepsPage}
            consent={{ ...consentStep, state: 'given', giveUrl: null }}
            pay={{ kind: 'redirect', url: PAY_AT }}
        />,
    );
    expect(screen.getAllByText(left)).toHaveLength(2);
    steps.unmount();

    renderKit(<Pay {...payPage} payUrl={`${PAY_AT}-other`} />);
    expect(screen.queryByText(left)).toBeNull();
});
