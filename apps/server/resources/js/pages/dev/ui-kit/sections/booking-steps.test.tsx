// The gallery section of the booking steps renders, with no axe violation.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import BookingStepsSection from './booking-steps';

it('shows every part', async () => {
    const { container } = renderKit(<BookingStepsSection />);

    expect(screen.getByRole('timer')).toHaveTextContent('10:00');
    expect(
        screen.getByRole('button', { name: 'Use my earlier words' }),
    ).toBeVisible();
    expect(screen.getByRole('button', { name: 'Give consent' })).toBeVisible();
    await expectNoAxeViolations(container);
});
