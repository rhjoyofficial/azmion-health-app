// AD-38 live preview in a real browser (plan-WP-09 decision 27; WP-09 step 5, round 1 finding
// R1-13). The preview answer carries the new primary scale; the preview must paint with it: the
// "Book a doctor" button and the website bar take primary/600, the queue link primary/700. Before
// the fix the theme tokens stayed resolved on :root and the preview kept the old teal.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { BrandPreview } from '@/kit/admin/brand-preview';
import { lightPrimaryPreview, LIGHT_PRIMARY } from '@/kit/test/admin-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';

function rgb(hex: string): string {
    const [r, g, b] = [1, 3, 5].map((at) =>
        parseInt(hex.slice(at, at + 2), 16),
    );

    return `rgb(${r}, ${g}, ${b})`;
}

describe('brand preview, answered colours', () => {
    it('paints the primary parts with the answered scale (Light)', async () => {
        const { cssVars } = lightPrimaryPreview();
        await renderKitPage(
            <BrandPreview
                name="Dorodi"
                logoUrl={null}
                supportPhone="01334000000"
                cssVars={cssVars}
            />,
            { theme: 'light', locale: 'en', url: '/admin/brand' },
        );

        const book = screen.getByText('Book a doctor');
        const link = screen.getByRole('link', { name: 'Open the queue' });

        await expect
            .poll(() => getComputedStyle(book).backgroundColor)
            .toBe(rgb(LIGHT_PRIMARY));
        expect(getComputedStyle(link).color).toBe(
            rgb(cssVars['--dorodi-primary-700']!),
        );
    });
});
