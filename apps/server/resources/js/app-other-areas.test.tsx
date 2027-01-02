// app.tsx itself, with the real Inertia, on the way from the website into another area (NFR-03): the list of the pages and words
// of the other areas is no part of the first script of a visitor. It is asked for together with the page, not after it, and while
// it is on its way the page before it stays, with the progress bar and without a single key. When it never comes: the journey
// "a part of another area that does not come" in tests/site/page-journeys.mjs, because only a browser shows what a browser keeps.
import { http, router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { appIsAtRest } from '@/kit/test/app-at-rest';
import { messagesFor } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';
import { emptyHome } from '@/pages/patient/home-fixtures';

const list = vi.hoisted(() => {
    let come = () => {};
    const here = new Promise<void>((resolve) => (come = resolve));

    return { asked: 0, here, come: () => come() };
});

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));
vi.mock('@/work-areas', async (importOriginal) => {
    list.asked += 1;
    await list.here;

    return importOriginal();
});

function serve(path: string) {
    return {
        component: path === '/app' ? 'patient/home' : 'website/faq',
        url: path,
        version: null,
        props: {
            ...siteProps('bn'),
            ...(path === '/app'
                ? {
                      ...emptyHome,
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

it('the page of the website stays until the list of the other areas is there, and the list does not wait for the page', async () => {
    // The app draws by itself here, not inside a test helper.
    (
        globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
    ).IS_REACT_ACT_ENVIRONMENT = false;
    vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    let answer = () => {};
    const answered = new Promise<void>((resolve) => (answer = resolve));
    http.setClient({
        request: async ({ url }) => {
            await answered;

            return {
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify(
                    serve(new URL(url, window.location.href).pathname),
                ),
            };
        },
    });
    document.documentElement.lang = 'bn';
    window.history.replaceState(null, '', '/bn/faq');
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve('/bn/faq'));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);
    const keys: string[] = [];
    new MutationObserver(() => {
        keys.push(
            ...(place.textContent.match(
                /\b(?:nav|auth|accounts|common)\.[a-z_]+\.[a-z_.]+/g,
            ) ?? []),
        );
    }).observe(place, { childList: true, subtree: true, characterData: true });

    await import('./app');
    await waitFor(() => expect(faq()).not.toBeNull(), wait);
    expect(list.asked).toBe(0);

    router.visit('/app');
    // The server has not answered yet.
    await waitFor(() => expect(list.asked).toBe(1), wait);

    answer();
    await waitFor(
        () => expect(document.getElementById('nprogress')).not.toBeNull(),
        wait,
    );
    await import('./pages/patient/home');
    await new Promise((next) => setTimeout(next, 200));
    expect(faq()).not.toBeNull();
    expect(account()).toEqual([]);

    list.come();
    await waitFor(() => expect(account()).not.toEqual([]), wait);
    expect(faq()).toBeNull();
    expect(keys).toEqual([]);
    await appIsAtRest();
}, 60_000);
