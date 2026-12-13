// Round 1 bug 1 (screenshot loop 13 Dec): an Inertia visit that changes prefs.locale or
// prefs.digits must change the kit words and digits without a full page reload. Only English is
// loaded at start here, as on a fresh English page.
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { useI18n } from '@/kit/i18n/i18n';
import { setPageProps } from '@/kit/test/setup';
import UiKit from '@/pages/dev/ui-kit';
import { KitRoot, preloadMessages } from './kit-root';

vi.mock('@/pages/dev/ui-kit/sections/basics', () => ({ default: () => null }));
vi.mock('@/pages/dev/ui-kit/sections/forms', () => ({ default: () => null }));
vi.mock('@/pages/dev/ui-kit/sections/feedback', () => ({
    default: () => null,
}));
vi.mock('@/pages/dev/ui-kit/sections/data', () => ({ default: () => null }));
vi.mock('@/pages/dev/ui-kit/sections/navigation', () => ({
    default: () => null,
}));

const brand = {
    name_en: 'Dorodi',
    name_bn: 'দরদী',
    name: 'Dorodi',
    logo_url: '/brand/dorodi-mark-full-colour.svg',
    css_vars: {},
    version: 'v1',
};

function prefs(locale: 'bn' | 'en', digits: 'latin' | 'bangla') {
    return {
        locale,
        locales: ['bn', 'en'],
        digits,
        number_grouping: 'lakh',
        large_text: false,
        low_data: false,
        theme: 'light',
    };
}

function Words() {
    const { t } = useI18n();

    return (
        <p data-testid="words">
            {t('common.loading')} / {t('nav.sidebar.count', { count: 12 })}
        </p>
    );
}

const switches = {
    lang: null,
    theme: null,
    digits: null,
    large: null,
    low: null,
    brand: null,
};

describe('KitRoot on an Inertia visit', () => {
    it('shows the new language and digits after the visit, with no reload', async () => {
        await preloadMessages('en');
        setPageProps({ brand, prefs: prefs('en', 'latin') });
        const view = render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );
        expect(screen.getByTestId('words')).toHaveTextContent(
            'Loading / 12 waiting',
        );

        // The visit: Inertia gives the persistent layout new page props.
        setPageProps({ brand, prefs: prefs('bn', 'bangla') });
        view.rerender(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(
            await screen.findByText(
                'লোড হচ্ছে / ১২টি অপেক্ষায়',
                {},
                { timeout: 5000 },
            ),
        ).toBeInTheDocument();
    });

    it('turns the gallery into Bangla when its language switch is followed', async () => {
        await preloadMessages('en');
        setPageProps({ brand, prefs: prefs('en', 'latin'), switches });
        const view = render(
            <KitRoot>
                <UiKit switches={switches} />
            </KitRoot>,
        );
        expect(
            screen.getByRole('heading', { level: 1, name: 'UI kit' }),
        ).toBeInTheDocument();

        const bangla = { ...switches, lang: 'bn' };
        setPageProps({ brand, prefs: prefs('bn', 'latin'), switches: bangla });
        view.rerender(
            <KitRoot>
                <UiKit switches={bangla} />
            </KitRoot>,
        );

        expect(
            await screen.findByRole('heading', { level: 1, name: 'ইউআই কিট' }),
        ).toBeInTheDocument();
    });
});
