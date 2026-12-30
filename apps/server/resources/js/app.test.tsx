// app.tsx itself, with the real Inertia, on a small server that answers as SharedUiProps does (the two switch
// cookies win): the words of each surface are there when its page shows (plan-WP-10, lead decision K5),
// and Back never brings back the old values of Large text and Low data (K4). One test, in this order: the
// router and the history belong to the document.
import { http, router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vite-plus/test';
import { loadMessages } from '@/kit/i18n/messages';
import { progressBarIsGone } from '@/kit/test/progress-bar';
import { messagesFor } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));
vi.mock('@/kit/i18n/messages', async (importOriginal) => {
    const original =
        await importOriginal<typeof import('@/kit/i18n/messages')>();

    return { ...original, loadMessages: vi.fn(original.loadMessages) };
});

const COMPONENTS: Record<string, string> = {
    '/bn': 'website/home',
    '/bn/faq': 'website/faq',
    '/account/freeze': 'website/freeze',
};
const content = siteContentProps('bn');
const CONTENT: Record<string, object> = {
    '/bn': content.home,
    '/bn/faq': content.faq,
};
const HOME = content.home.hero!.headline;
const FAQ = content.faq.seo.title;
const asked: string[] = [];

function serve(path: string) {
    asked.push(path);
    const shared = siteProps('bn');
    const isOn = (name: string) =>
        document.cookie.split('; ').includes(`${name}=1`);

    return {
        component: COMPONENTS[path]!,
        url: path,
        version: null,
        props: {
            ...shared,
            prefs: {
                ...shared.prefs,
                large_text: isOn('dorodi_large_text'),
                low_data: isOn('dorodi_low_data'),
            },
            state: 'invalid',
            actions: { home: '/bn' },
            ...CONTENT[path],
        },
    };
}

const root = document.documentElement;
const heading = (name: string) =>
    screen.findByRole('heading', { level: 1, name }, { timeout: 20_000 });
const footer = () => within(screen.getByRole('contentinfo'));

it('two visits, a switch and Back; then a page of another surface', async () => {
    // The app draws by itself here, not inside a test helper.
    (
        globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
    ).IS_REACT_ACT_ENVIRONMENT = false;
    vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    http.setClient({
        request: ({ url }) =>
            Promise.resolve({
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify(
                    serve(new URL(url, window.location.href).pathname),
                ),
            }),
    });
    root.lang = 'bn';
    window.history.replaceState(null, '', '/bn');
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve('/bn'));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);

    await import('./app');
    await heading(HOME);
    expect.soft(vi.mocked(loadMessages).mock.calls).toEqual([['bn', 'site']]);

    router.visit('/bn/faq');
    await heading(FAQ);
    const user = userEvent.setup();
    await user.click(footer().getByRole('button', { name: 'বড় লেখা' }));
    await waitFor(() => expect(root).toHaveClass('large-text'));
    await user.click(footer().getByRole('button', { name: 'কম ডেটা' }));
    await waitFor(() => expect(root).toHaveAttribute('data-low-data'));
    expect(asked).toEqual(['/bn', '/bn/faq', '/bn/faq', '/bn/faq']);

    // Back: the entry was kept before the switches were pressed.
    window.history.back();
    await heading(HOME);
    await waitFor(() => expect(asked).toHaveLength(5));
    expect(asked.at(-1)).toBe('/bn');
    await waitFor(() => {
        expect(root).toHaveClass('large-text');
        expect(root).toHaveAttribute('data-low-data');
        expect(
            footer().getByRole('button', { name: 'বড় লেখা' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    // Forward: this entry has the values of the cookies, so nothing is asked again.
    window.history.forward();
    await heading(FAQ);
    expect(root).toHaveClass('large-text');
    expect(asked).toHaveLength(5);
    // The website never asked for more than its own words.
    expect
        .soft(new Set(vi.mocked(loadMessages).mock.calls.map(String)))
        .toEqual(new Set(['bn,site']));

    // Another surface: its words are there when the page shows, no key stands on the page.
    router.visit('/account/freeze');
    await heading(messagesFor('bn')['auth.freeze.title']!);
    expect
        .soft(vi.mocked(loadMessages).mock.calls.map(String))
        .toContain('bn,patient');
    expect.soft(document.body.textContent).not.toContain('auth.freeze');
    await progressBarIsGone();
}, 60_000);
