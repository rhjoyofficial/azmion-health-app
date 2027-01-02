// BrandPreview (plan-WP-09 decision 27, spec/06 AD-38): the patient app, the doctor app, the
// website header and the prescription header painted inside one scoped container with the CSS
// variables the server's preview answered. Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { BrandPreview } from '@/kit/admin/brand-preview';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';

const cssVars = {
    '--color-surface-primary': '#0E7C74',
    '--color-text-on-primary': '#FFFFFF',
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'brand preview, %s',
    (_name, look) => {
        it('shows the four places with the name and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <BrandPreview
                    name="Dorodi"
                    logoUrl={null}
                    supportPhone="01334000000"
                    cssVars={cssVars}
                />,
                { locale: look.locale },
            );

            expect(
                screen.getAllByRole('img', { name: 'Dorodi' }).length,
            ).toBeGreaterThanOrEqual(4);
            expect(screen.getAllByText('01334000000').length).toBeGreaterThan(
                0,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('brand preview', () => {
    it('scopes the server CSS variables to its own container', () => {
        renderKit(
            <BrandPreview
                name="Dorodi"
                logoUrl="/brand/logo/f1"
                supportPhone="01334000000"
                cssVars={cssVars}
            />,
        );

        const scope = screen.getByTestId('brand-preview-scope');
        expect(scope.style.getPropertyValue('--color-surface-primary')).toBe(
            '#0E7C74',
        );
        expect(
            document.documentElement.style.getPropertyValue(
                '--color-surface-primary',
            ),
        ).toBe('');
        expect(scope.querySelector('img')).toHaveAttribute(
            'src',
            '/brand/logo/f1',
        );
        expect(screen.getAllByText('Dorodi')).toHaveLength(4);
    });

    it('only custom properties pass into the container style', () => {
        renderKit(
            <BrandPreview
                name="Dorodi"
                logoUrl={null}
                supportPhone=""
                cssVars={{ color: 'red', '--color-text-primary': '#1B1F23' }}
            />,
        );

        const scope = screen.getByTestId('brand-preview-scope');
        expect(scope.style.getPropertyValue('color')).toBe('');
        expect(scope.style.getPropertyValue('--color-text-primary')).toBe(
            '#1B1F23',
        );
    });
});
