// The error page after a form without Inertia (WALK-W12A-2, finding A): the address of a write answers no GET, so neither "Reload" nor the reload of
// the browser may ask for it. The real client of Inertia, only the server is played.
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

it('ends no form in an address that cannot be opened: "Reload" opens the last page', async () => {
    const asked = playServer(() => ({
        page: serverPage('patient/home', LAST),
    }));
    // A form without Inertia: the browser itself has opened the answer, under the address of the write.
    await startApp(
        { 'patient/home': () => <h1>The last page</h1>, error: ErrorScreen },
        serverPage('error', '/app/some/write', {
            status: 500,
            lastPage: `${LAST}?day=2027-01-18`,
        }),
    );

    await expect.poll(heading).toContain('500');
    // Also for the reload of the browser itself: the address bar names a page.
    await expect
        .poll(() => window.location.pathname + window.location.search)
        .toBe(`${LAST}?day=2027-01-18`);

    await userEvent.click(
        browser.getByRole('button', {
            name: w('en', 'feedback.error_page.reload'),
        }),
    );
    await expect.poll(heading).toBe('The last page');
    expect(asked.at(-1)).toEqual({ method: 'GET', path: LAST });
});
