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
        // The longest section of the gallery, and axe reads all of it: on a PC that runs other
        // work it took 5.1 seconds, just over the common limit of 5 (three groups saw it on 25 Dec 2026).
        20_000,
    );

    it('shows Bangla digits when the setting says so', () => {
        renderKit(<FormsSection />, { locale: 'bn', digits: 'bangla' });

        expect(screen.getAllByDisplayValue('১২,৫০,০০০').length).toBeGreaterThan(
            0,
        );
    });
});
