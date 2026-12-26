// The error page after a write (WALK-W12A-2, finding A): the address of a write answers no GET, so neither "Reload" nor the reload of
// the browser may ask for it. The real client of Inertia, only the server is played.
import { router } from '@inertiajs/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { serverPage, startApp } from '@/kit/test/real-app';
import ErrorScreen from './error';

vi.unmock('@inertiajs/react');

const LAST = '/app/people/p1/bookings/b2';
const startUrl = window.location.href;
const heading = () => document.querySelector('h1')?.textContent;

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('ends no write in an address that cannot be opened: "Reload" opens the last page', async () => {
    let failing = true;
    const asked = playServer((one) =>
        failing && one.method === 'POST'
            ? {
                  status: 500,
                  page: serverPage('error', one.path, {
                      status: 500,
                      lastPage: `${LAST}?day=2027-01-18`,
                  }),
              }
            : { page: serverPage('patient/home', LAST) },
    );
    await startApp(
        { 'patient/home': () => <h1>The last page</h1>, error: ErrorScreen },
        serverPage('patient/home', LAST),
    );

    // A write that does not say that it keeps its page, as most of the app sends them.
    router.post('/app/some/write');
    await expect.poll(heading).toContain('500');
    // Also for the reload of the browser itself: the address bar names a page.
    await expect
        .poll(() => window.location.pathname + window.location.search)
        .toBe(`${LAST}?day=2027-01-18`);

    failing = false;
    await userEvent.click(
        browser.getByRole('button', {
            name: w('en', 'feedback.error_page.reload'),
        }),
    );
    await expect.poll(heading).toBe('The last page');
    expect(asked.at(-1)).toEqual({ method: 'GET', path: LAST });
});
