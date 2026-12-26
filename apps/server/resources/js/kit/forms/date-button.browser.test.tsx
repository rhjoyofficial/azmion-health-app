// The calendar button of the date field (plan-WP-10 decision 38): 44 px each way, inside its field, beside the date and not
// on it.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { DateInput } from './date-input';

it.each([
    [360, false],
    [360, true],
    [1280, false],
])(
    'is 44 px at %i px, large text %s, and stays in the field',
    async (width, largeText) => {
        await page.viewport(width, 600);
        await renderKitPage(<DateInput aria-label="Day" />, { largeText });
        const field = screen.getByRole('textbox', { name: 'Day' });
        const button = screen
            .getByRole('button', { name: 'Choose a date from the calendar' })
            .getBoundingClientRect();
        const box = field.getBoundingClientRect();

        expect(button.width).toBeGreaterThan(43.9);
        expect(button.height).toBeGreaterThan(43.9);
        expect(button.top).toBeGreaterThanOrEqual(box.top - 0.5);
        expect(button.bottom).toBeLessThanOrEqual(box.bottom + 0.5);
        expect(button.right).toBeLessThanOrEqual(box.right + 0.5);
        expect(button.left).toBeGreaterThanOrEqual(
            box.right - parseFloat(getComputedStyle(field).paddingRight) - 1.5,
        );
    },
);
