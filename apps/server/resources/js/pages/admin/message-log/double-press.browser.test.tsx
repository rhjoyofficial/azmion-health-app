// Two very quick presses on "Search" are one search (plan-WP-15 decision 18): each one is a line in the audit log and counts for the limit
// of the staff user. With the real button, the real client of Inertia and a real browser.
import { afterAll, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { QUICK } from '@/kit/test/browser-presses';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import MessageLog from './index';
import { logPage } from './samples';

vi.unmock('@inertiajs/react');

const LOG = '/admin/message-log';
const startUrl = window.location.href;
const shared = {
    sessionTimeout: null,
    stepUp: { url: '/admin/step-up', method: 'totp', minutes: 15 },
};
const all = () => serverPage('log', LOG, { ...shared, ...logPage() });
let isStarted = false;

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

const ways: typeof QUICK = {
    ...QUICK,
    'with Enter in the field': async () => {
        await userEvent.click(browser.getByRole('textbox'));
        await userEvent.keyboard('{Enter}{Enter}');
    },
};

it.each(Object.entries(ways))(
    'searches once for a number, %s',
    async (_name, press) => {
        const answer = Promise.withResolvers<void>();
        const asked = playServer(({ method }) =>
            method === 'POST'
                ? {
                      page: serverPage('log', `${LOG}?search=1`, {
                          ...shared,
                          ...logPage({ searchedFor: '01XXXXXX123' }),
                      }),
                      after: answer.promise,
                  }
                : { page: all() },
        );
        const searches = () =>
            asked.filter(({ method }) => method === 'POST').length;

        if (isStarted) {
            await openPage(LOG);
        } else {
            isStarted = true;
            await startApp({ log: MessageLog }, all());
        }

        await browser.getByRole('textbox').fill('01711000123');
        const search = browser.getByRole('button', { name: 'Search' });
        await press(search);
        await expect.element(search).toHaveAttribute('aria-disabled', 'true');
        // And one more while it is on its way.
        await press(search);
        expect(searches()).toBe(1);

        answer.resolve();
        await expect
            .element(browser.getByText('Messages to 01XXXXXX123'))
            .toBeVisible();
        expect(searches()).toBe(1);
    },
);
