// app.tsx itself, with the real Inertia, on the way from the website into another area and with Back (NFR-03, the
// stylesheet of the website alone): the page of the other area is not shown before the whole stylesheet is there, so
// nobody sees it without its look, and after that nothing is waited for again.
import { http, router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { loadMessages } from '@/kit/i18n/messages';
import { progressBarIsGone } from '@/kit/test/progress-bar';
import { messagesFor } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));

function serve(path: string) {
    return {
        component: path === '/app' ? 'patient/home' : 'website/faq',
        url: path,
        version: null,
        props: {
            ...siteProps('bn'),
            ...(path === '/app'
                ? {
                      auth: {
                          user: { id: 'u1', name: 'Morium Khatun' },
                          permissions: [],
                      },
                  }
                : siteContentProps('bn').faq),
        },
    };
}

const FAQ = siteContentProps('bn').faq.seo.title;
const wait = { timeout: 20_000 };
const faq = () => screen.queryByRole('heading', { level: 1, name: FAQ });
const account = () =>
    screen.queryAllByRole('link', {
        name: messagesFor('bn')['nav.patient.account']!,
    });
const sheets = () => [
    ...document.head.querySelectorAll<HTMLLinkElement>(
        'link[rel="stylesheet"]',
    ),
];

it('the whole stylesheet comes before the first page of another area, once, and Back needs nothing', async () => {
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
    document.documentElement.lang = 'bn';
    document.head.innerHTML =
        '<meta name="app-styles" content="/build/assets/app-1.css">';
    window.history.replaceState(null, '', '/bn/faq');
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve('/bn/faq'));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);

    await import('./app');
    await waitFor(() => expect(faq()).not.toBeNull(), wait);
    expect(sheets()).toEqual([]);

    router.visit('/app');
    await waitFor(() => expect(sheets()).toHaveLength(1), wait);
    // Everything else of the page is here, only the stylesheet is not.
    await Promise.all([
        import('./pages/patient/home'),
        loadMessages('bn', 'patient'),
    ]);
    await new Promise((next) => setTimeout(next, 200));
    expect(account()).toEqual([]);
    expect(faq()).not.toBeNull();

    sheets()[0]!.dispatchEvent(new Event('load'));
    await waitFor(() => expect(account()).not.toEqual([]), wait);
    expect(faq()).toBeNull();

    window.history.back();
    await waitFor(() => expect(faq()).not.toBeNull(), wait);
    window.history.forward();
    await waitFor(() => expect(account()).not.toEqual([]), wait);
    expect(sheets()).toHaveLength(1);

    // The app stays mounted here and loads its toasts a moment later. Ended before that, they would come into a window that is gone.
    await import('./kit/feedback/toast');
    await new Promise((next) => setTimeout(next, 200));
    await progressBarIsGone();
}, 60_000);
