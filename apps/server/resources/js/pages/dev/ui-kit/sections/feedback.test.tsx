// The group B gallery section renders every component in both languages with no axe violation.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FeedbackSection from './feedback';

describe('gallery: feedback section', () => {
    it.each(['en', 'bn'] as const)(
        'renders every component in %s with no axe violation',
        async (locale) => {
            const { container } = renderKit(<FeedbackSection />, { locale });

            expect(container.querySelectorAll('[data-kind]')).toHaveLength(5);
            expect(container.querySelectorAll('[data-tone]')).toHaveLength(5);
            expect(
                screen.getAllByRole('link', { name: /999/ }).length,
            ).toBeGreaterThanOrEqual(2);
            await expectNoAxeViolations(container);
        },
    );

    it('opens the reason-required dialog from the gallery', async () => {
        const user = userEvent.setup();
        renderKit(<FeedbackSection />);

        await user.click(screen.getByRole('button', { name: 'Open record' }));

        expect(
            await screen.findByRole('alertdialog', {
                name: 'Open this record in an emergency?',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getAllByRole('button', { name: 'Open record' }).at(-1),
        ).toBeDisabled();
    });
});
