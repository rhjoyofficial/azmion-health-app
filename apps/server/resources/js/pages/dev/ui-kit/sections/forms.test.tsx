// The group F gallery section renders in both languages and passes axe (contrast off in jsdom).
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FormsSection from './forms';

describe('gallery: forms section', () => {
    it.each(['en', 'bn'] as const)(
        'renders every row in %s',
        async (locale) => {
            const { container } = renderKit(<FormsSection />, { locale });

            expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(
                12,
            );
            expect(container.textContent).not.toMatch(
                /forms\.[a-z_]+\.[a-z_]+/,
            );
            await expectNoAxeViolations(container);
        },
    );

    it('shows Bangla digits when the setting says so', () => {
        renderKit(<FormsSection />, { locale: 'bn', digits: 'bangla' });

        expect(screen.getAllByDisplayValue('১২,৫০,০০০').length).toBeGreaterThan(
            0,
        );
    });
});
