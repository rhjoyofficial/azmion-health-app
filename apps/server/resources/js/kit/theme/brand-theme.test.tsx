import { render } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { brandCss, BrandThemeProvider, currentBrandName } from './brand-theme';

const brand = {
    name_en: 'Dorodi',
    name_bn: 'দরদী',
    name: 'দরদী',
    logo_url: '/brand/dorodi-mark-full-colour.svg',
    css_vars: {
        '--dorodi-primary-600': '#6B3FA0',
        '--text-primary': '#0F1B2A',
    },
    version: 'abc',
};

describe('brandCss()', () => {
    it('builds the Light rule from fixed names and hex values', () => {
        expect(brandCss(brand.css_vars)).toBe(
            ':root:not(.dark) {\n    --dorodi-primary-600: #6B3FA0;\n    --text-primary: #0F1B2A;\n}',
        );
    });

    it('drops anything that is not a variable name and a #RRGGBB value', () => {
        expect(
            brandCss({
                '--ok': '#ABCDEF',
                '--bad': 'red;}</style><script>',
                color: '#000000',
            }),
        ).toBe(':root:not(.dark) {\n    --ok: #ABCDEF;\n}');
    });
});

describe('BrandThemeProvider', () => {
    it('writes the brand into the style element after a client visit and remembers the name', () => {
        const style = document.createElement('style');
        style.id = 'brand-theme';
        document.head.append(style);

        render(
            <BrandThemeProvider brand={brand}>
                <p>page</p>
            </BrandThemeProvider>,
        );

        expect(style.textContent).toContain('--dorodi-primary-600: #6B3FA0;');
        expect(currentBrandName()).toBe('দরদী');
        style.remove();
    });
});
