// The gallery section of the pieces before a booking renders, with no axe violation.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import BookingFindSection from './booking-find';

it('shows the line with 999, the numbers and the picker', async () => {
    const { container } = renderKit(<BookingFindSection />);

    expect(screen.getByRole('link', { name: /999/ })).toBeVisible();
    expect(screen.getByRole('link', { name: /16263/ })).toBeVisible();
    expect(screen.getByRole('button', { name: /4:00 pm/ })).toHaveAttribute(
        'aria-pressed',
        'true',
    );
    await expectNoAxeViolations(container);
});
