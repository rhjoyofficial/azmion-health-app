// Renders a whole page for `pnpm test:browser` the way app.tsx does: TooltipProvider, KitRoot (brand,
// words, digits, theme, large text from the shared props) and the page, with the shared props the
// server sends (SharedUiProps), so the real CSS paints what a user would see.
import { render } from '@testing-library/react';
import type { ReactElement } from 'react';
import { expect } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import type { Locale } from '@/types/ui-kit';
import { areaOfThisTest, pageOfThisTest } from './area-words';
import { setPageProps } from './browser-setup';

export * from './site-fixtures-content';
export * from './site-fixtures-doctors';
export * from './site-fixtures-videos';

export type Theme = 'light' | 'dark';

export const combinations: { theme: Theme; locale: Locale }[] = [
    { theme: 'light', locale: 'bn' },
    { theme: 'light', locale: 'en' },
    { theme: 'dark', locale: 'bn' },
    { theme: 'dark', locale: 'en' },
];

export async function renderKitPage(
    page: ReactElement,
    {
        theme = 'light',
        locale = 'en',
        url = '/test',
        largeText = false,
        cssVars = {},
        props = {},
    }: {
        theme?: Theme;
        locale?: Locale;
        url?: string;
        largeText?: boolean;
        cssVars?: Record<string, string>;
        props?: Record<string, unknown>;
    } = {},
) {
    const area = areaOfThisTest();
    await Promise.all([
        preloadMessages('bn', area),
        preloadMessages('en', area),
    ]);

    setPageProps(
        {
            auth: { user: null, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
            brand: {
                name_en: 'Dorodi',
                name_bn: 'দরদী',
                name: locale === 'bn' ? 'দরদী' : 'Dorodi',
                // The real bundled mark (BrandTheme::DEFAULT_LOGO, served from public/brand/).
                logo_url: '/brand/dorodi-mark-full-colour.svg',
                css_vars: cssVars,
                version: Object.keys(cssVars).length > 0 ? 'alt' : 'design',
            },
            prefs: {
                locale,
                locales: ['bn', 'en'],
                digits: locale === 'bn' ? 'bangla' : 'latin',
                number_grouping: 'lakh',
                large_text: largeText,
                low_data: false,
                theme,
            },
            ...props,
        },
        url,
        pageOfThisTest(),
    );

    const view = render(
        <TooltipProvider delayDuration={0}>
            <KitRoot>{page}</KitRoot>
        </TooltipProvider>,
    );

    await expect.poll(() => document.documentElement.lang).toBe(locale);
    await expect
        .poll(() => document.documentElement.classList.contains('dark'))
        .toBe(theme === 'dark');
    await document.fonts.ready;

    return view;
}
