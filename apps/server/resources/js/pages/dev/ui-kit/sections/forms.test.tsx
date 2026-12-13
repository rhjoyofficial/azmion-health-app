// The group F gallery section renders in both languages and passes axe (contrast off in jsdom).
import { screen } from '@testing-library/react';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FormsSection from './forms';

describe('gallery: forms section', () => {
    // jsdom has no ResizeObserver (Radix tabs and input-otp measure with it).
    beforeAll(() => {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
    });
    afterAll(() => {
        vi.unstubAllGlobals();
    });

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
