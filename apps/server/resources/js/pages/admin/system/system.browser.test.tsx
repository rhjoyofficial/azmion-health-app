// The page of our services in a real browser (AD-59): it fits a small phone, and two very quick presses on "I have seen it" are
// one. looks.browser.test.tsx has both languages and large letters.
import { afterAll, beforeEach, expect, it, vi } from 'vite-plus/test';
import { page as browser } from 'vite-plus/test/browser/context';
import { QUICK } from '@/kit/test/browser-presses';
import { expectFits } from '@/kit/test/browser-shots';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import System from './index';
import { systemPage } from './samples';

vi.unmock('@inertiajs/react');

const PAGE = '/admin/system';
const startUrl = window.location.href;
const all = () =>
    serverPage('system', PAGE, { sessionTimeout: null, ...systemPage() });
let isStarted = false;

async function show() {
    if (isStarted) {
        await openPage(PAGE);
    } else {
        isStarted = true;
        await startApp({ system: System }, all());
    }
}

beforeEach(() => browser.viewport(1280, 900));

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

it.each([320, 1280])('fits %i pixels', async (width) => {
    playServer(() => ({ page: all() }));
    await browser.viewport(width, 900);
    await show();
    await expect
        .element(browser.getByRole('button', { name: /^I have seen it/ }))
        .toBeVisible();

    expectFits(width);
});

it.each(Object.entries(QUICK))('is seen once, %s', async (_name, press) => {
    const answer = Promise.withResolvers<void>();
    const asked = playServer(({ method }) =>
        method === 'POST'
            ? { page: all(), after: answer.promise }
            : { page: all() },
    );
    const posts = () => asked.filter(({ method }) => method === 'POST').length;
    await show();

    await press(browser.getByRole('button', { name: /^I have seen it/ }));
    await vi.waitFor(() => expect(posts()).toBe(1));
    answer.resolve();
    await new Promise((done) => setTimeout(done, 300));
    expect(posts()).toBe(1);
});
