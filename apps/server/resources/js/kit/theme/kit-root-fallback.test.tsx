// Verifier round 2, LOW 5: when the words of the page language cannot load, the page never goes
// blank. preloadMessages (awaited by app.tsx before the first paint) does not throw; KitRoot shows
// the other language with a visible notice, or the bare keys with the notice when both failed.
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { messagesFor } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { Locale } from '@/types/ui-kit';
// Loaded here, while the file is collected (no per-test timeout there), so that no test pays for
// it: the first import of kit-root in a worker loads lucide-react (about 1.0 to 1.2 s, through the
// toast) and @inertiajs/react (about 0.4 s). vi.resetModules() does not unload npm packages, so
// freshKitRoot() below only runs our own small modules again (about 2 ms). Before this line the
// first test took 1.4 to 1.9 s alone, 3.4 s inside `pnpm test` and over the 5 s limit on a busy
// PC (WP-07 verifier round 2, N13); with it, about 15 ms.
import './kit-root';

vi.mock('@/kit/i18n/messages', () => ({ loadMessages: vi.fn() }));

const brand = {
    name_en: 'Dorodi',
    name_bn: 'দরদী',
    name: 'দরদী',
    logo_url: '/brand/dorodi-mark-full-colour.svg',
    css_vars: {},
    version: 'v1',
};

function pageIn(locale: Locale) {
    setPageProps({
        brand,
        prefs: {
            locale,
            locales: ['bn', 'en'],
            digits: locale === 'bn' ? 'bangla' : 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
    });
}

/**
 * A fresh kit-root module (its language map is module state) with the given loader, and a
 * component that reads the words through the same fresh i18n module (one React context).
 */
async function freshKitRoot(failing: Locale[]) {
    vi.resetModules();
    const { loadMessages } = await import('@/kit/i18n/messages');
    vi.mocked(loadMessages).mockImplementation((locale: Locale) =>
        failing.includes(locale)
            ? Promise.reject(new Error(`no ${locale} words`))
            : Promise.resolve(messagesFor(locale)),
    );

    const { useI18n } = await import('@/kit/i18n/i18n');

    function Words() {
        const { t } = useI18n();

        return <p data-testid="words">{t('common.loading')}</p>;
    }

    return { ...(await import('./kit-root')), Words };
}

describe('KitRoot when the words cannot load', () => {
    beforeEach(() => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
    });

    it('does not throw from preloadMessages, so app.tsx still mounts', async () => {
        const { preloadMessages } = await freshKitRoot(['bn', 'en']);

        await expect(preloadMessages('bn')).resolves.toBeUndefined();
    });

    it('shows the other language with a visible notice', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot(['bn']);
        await preloadMessages('bn');
        pageIn('bn');

        render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(screen.getByTestId('words')).toHaveTextContent('Loading');
        expect(screen.getByRole('alert')).toHaveTextContent(/\S/u);
    });

    it('still renders the page, with the notice, when both languages failed', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot([
            'bn',
            'en',
        ]);
        await preloadMessages('en');
        pageIn('en');

        render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(screen.getByTestId('words')).toBeInTheDocument();
        expect(screen.getByRole('alert')).toHaveTextContent(/\S/u);
    });

    it('shows the notice when a language picked later fails to load', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot(['bn']);
        await preloadMessages('en');
        pageIn('bn');

        render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(await screen.findByRole('alert')).toHaveTextContent(/\S/u);
        expect(screen.getByTestId('words')).toHaveTextContent('Loading');
    });

    it('shows no notice when the words load', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot([]);
        await preloadMessages('en');
        pageIn('en');

        render(
            <KitRoot>
                <Words />
            </KitRoot>,
        );

        expect(screen.getByTestId('words')).toHaveTextContent('Loading');
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
