// Words by area (plan-WP-10, lead decision K5) in one session that goes from area to area: the words that are
// here stay, a language switch loads the area on the screen, and an area whose words fail shows the
// other language, never a bare key next to words of the area before.
import { act, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Messages } from '@/kit/i18n/i18n';
import type { WordSurface } from '@/kit/i18n/surfaces';
import { currentTestPage, setPageProps } from '@/kit/test/setup';
import type { Locale } from '@/types/ui-kit';
import './kit-root';

vi.mock('@/kit/i18n/messages', () => ({ loadMessages: vi.fn() }));

const FILES: Record<string, Messages> = {
    'bn patient': { 'common.yes': 'হ্যাঁ', 'accounts.title': 'অ্যাকাউন্ট' },
    'en patient': { 'common.yes': 'Yes', 'accounts.title': 'Account' },
    'bn admin': { 'common.yes': 'হ্যাঁ', 'admin_nav.home': 'হোম' },
    'en admin': { 'common.yes': 'Yes', 'admin_nav.home': 'Home' },
};

function pageOf(component: string, locale: Locale) {
    setPageProps({
        brand: {
            name_en: 'Dorodi',
            name_bn: 'দরদী',
            name: 'Dorodi',
            logo_url: '/brand/dorodi-mark-full-colour.svg',
            css_vars: {},
            version: 'v1',
        },
        prefs: {
            locale,
            locales: ['bn', 'en'],
            digits: 'latin',
            number_grouping: 'lakh',
            large_text: false,
            low_data: false,
            theme: 'light',
        },
    });
    Object.assign(currentTestPage(), { component });
}

/** A fresh kit-root (its words are module state); the slots of `failing` do not load. */
async function freshKitRoot(failing: string[] = []) {
    vi.resetModules();
    const { loadMessages } = await import('@/kit/i18n/messages');
    const asked: string[] = [];
    vi.mocked(loadMessages).mockImplementation(
        (locale: Locale, surface: WordSurface = 'all') => {
            const slot = `${locale} ${surface}`;
            asked.push(slot);

            return failing.includes(slot)
                ? Promise.reject(new Error(`no ${slot}`))
                : Promise.resolve(FILES[slot]!);
        },
    );
    const { useI18n } = await import('@/kit/i18n/i18n');

    function Words({ keys }: { keys: string[] }) {
        const { t } = useI18n();

        return (
            <p data-testid="words">{keys.map((key) => t(key)).join(' / ')}</p>
        );
    }

    return { ...(await import('./kit-root')), Words, asked, failing };
}

const text = () => screen.getByTestId('words').textContent;

beforeEach(() => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
});

describe('from area to area in one session', () => {
    it('keeps the words that are here, and asks for an area once', async () => {
        const { KitRoot, preloadMessages, Words, asked } = await freshKitRoot();
        await preloadMessages('bn', 'patient');
        await preloadMessages('bn', 'admin');
        await preloadMessages('bn', 'patient');
        pageOf('admin/home', 'bn');

        render(
            <KitRoot>
                <Words keys={['accounts.title', 'admin_nav.home']} />
            </KitRoot>,
        );

        expect(text()).toBe('অ্যাকাউন্ট / হোম');
        expect(asked).toEqual(['bn patient', 'bn admin']);
    });

    it('a language switch loads the area on the screen, not the areas before', async () => {
        const { KitRoot, preloadMessages, Words, asked } = await freshKitRoot();
        await preloadMessages('bn', 'patient');
        await preloadMessages('bn', 'admin');
        pageOf('admin/home', 'bn');
        const page = (
            <KitRoot>
                <Words keys={['admin_nav.home']} />
            </KitRoot>
        );
        const view = render(page);
        expect(text()).toBe('হোম');

        pageOf('admin/home', 'en');
        view.rerender(
            <KitRoot>
                <Words keys={['admin_nav.home']} />
            </KitRoot>,
        );

        await waitFor(() => expect(text()).toBe('Home'));
        expect(asked).toEqual(['bn patient', 'bn admin', 'en admin']);
    });

    it('while the other language loads, no key shows, also when its words of another area are here', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot();
        await preloadMessages('en', 'patient');
        await preloadMessages('bn', 'admin');
        pageOf('admin/home', 'en');

        // Before the effect of KitRoot has loaded `en admin`.
        const seen: (string | null)[] = [];
        const watch = new MutationObserver(() =>
            seen.push(document.body.textContent),
        );
        watch.observe(document.body, { childList: true, subtree: true });
        render(
            <KitRoot>
                <Words keys={['common.yes', 'admin_nav.home']} />
            </KitRoot>,
        );
        seen.push(text());

        try {
            await waitFor(() => expect(text()).toBe('Yes / Home'));
        } finally {
            watch.disconnect();
        }

        expect(seen.filter((words) => words?.includes('admin_nav'))).toEqual(
            [],
        );
    });
});

describe('an area whose words cannot load', () => {
    it('shows the other language with the notice, not a bare key', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot([
            'bn admin',
        ]);
        await preloadMessages('bn', 'patient');
        await preloadMessages('bn', 'admin');
        pageOf('admin/home', 'bn');

        render(
            <KitRoot>
                <Words keys={['common.yes', 'admin_nav.home']} />
            </KitRoot>,
        );

        expect(text()).toBe('Yes / Home');
        expect(screen.getByRole('alert')).toHaveTextContent(/\S/u);
    });

    it('keeps the words that are here when both languages fail', async () => {
        const { KitRoot, preloadMessages, Words } = await freshKitRoot([
            'bn admin',
            'en admin',
        ]);
        await preloadMessages('en', 'patient');
        await preloadMessages('bn', 'patient');
        await preloadMessages('bn', 'admin');
        pageOf('admin/home', 'bn');

        render(
            <KitRoot>
                <Words keys={['common.yes']} />
            </KitRoot>,
        );

        expect(text()).toBe('হ্যাঁ');
        expect(screen.getByRole('alert')).toHaveTextContent(/\S/u);
    });

    it('is asked again at the next visit', async () => {
        const { KitRoot, preloadMessages, Words, failing } = await freshKitRoot(
            ['bn admin'],
        );
        await preloadMessages('bn', 'patient');
        await preloadMessages('bn', 'admin');
        pageOf('admin/home', 'bn');
        render(
            <KitRoot>
                <Words keys={['admin_nav.home']} />
            </KitRoot>,
        );
        expect(screen.getByRole('alert')).toBeInTheDocument();

        failing.length = 0;
        await act(() => preloadMessages('bn', 'admin'));

        expect(text()).toBe('হোম');
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
