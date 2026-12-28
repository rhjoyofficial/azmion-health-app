// The gallery section of the patient's money renders, with no axe violation.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import PaymentsSection from './payments';

it('shows a refund in every state', async () => {
    const { container } = renderKit(<PaymentsSection />);

    for (const state of [
        'requested',
        'approved',
        'initiated',
        'succeeded',
        'failed',
    ]) {
        expect(
            screen.getByText(w('en', `payments.refund.${state}`)),
        ).toBeVisible();
    }
    await expectNoAxeViolations(container);
});
