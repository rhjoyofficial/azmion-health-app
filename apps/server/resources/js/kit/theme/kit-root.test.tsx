import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { useI18n } from '@/kit/i18n/i18n';
import { setPageProps } from '@/kit/test/setup';
import { KitRoot, preloadMessages } from './kit-root';

const brand = {
    name_en: 'Dorodi',
    name_bn: 'দরদী',
    name: 'দরদী',
    logo_url: '/brand/dorodi-mark-full-colour.svg',
    css_vars: {},
    version: 'v1',
};

function Words() {
    const { t, locale, digits } = useI18n();

    return (
        <p>
            {locale} {digits} {t('common.loading')}
        </p>
    );
}

describe('KitRoot', () => {
    afterEach(() => {
        document.documentElement.className = '';
        document.documentElement.lang = '';
    });

    it('gives the page the server language, digits and words, and marks the html element', async () => {
        await preloadMessages('bn');
        setPageProps({
            brand,
            prefs: {
                locale: 'bn',
                locales: ['bn', 'en'],
                digits: 'bangla',
                number_grouping: 'lakh',
                large_text: true,
                low_data: false,
                theme: 'dark',
            },
        });

        render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(screen.getByText('bn bangla লোড হচ্ছে')).toBeInTheDocument();
        expect(document.documentElement.lang).toBe('bn');
        expect(document.documentElement).toHaveClass('large-text', 'dark');
    });
});
