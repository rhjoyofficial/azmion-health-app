// The page of deletions in a real browser (plan-WP-25, AD-58): it fits a small phone without scrolling sideways, and two very quick
// presses on "Delete them" let the stopped run go on once.
import { afterAll, beforeEach, expect, it, vi } from 'vite-plus/test';
import { page as browser } from 'vite-plus/test/browser/context';
import { QUICK } from '@/kit/test/browser-presses';
import { expectFits } from '@/kit/test/browser-shots';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import Deletions from './index';
import { deletionsPage } from './samples';

vi.unmock('@inertiajs/react');

const PAGE = '/admin/deletions';
const startUrl = window.location.href;
const all = () =>
    serverPage('deletions', PAGE, {
        sessionTimeout: null,
        stepUp: { url: '/admin/step-up', method: 'totp', minutes: 15 },
        ...deletionsPage(),
    });
let isStarted = false;

async function show() {
    if (isStarted) {
        await openPage(PAGE);
    } else {
        isStarted = true;
        await startApp({ deletions: Deletions }, all());
    }
}

beforeEach(() => browser.viewport(1280, 900));

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

it.each([320, 360, 1280])('fits %i pixels', async (width) => {
    playServer(() => ({ page: all() }));
    await browser.viewport(width, 900);
    await show();
    await expect
        .element(browser.getByRole('button', { name: /^Let it go on/ }))
        .toBeVisible();

    expectFits(width);
});

it.each(Object.entries(QUICK))(
    'lets the run go on once, %s',
    async (_name, press) => {
        const answer = Promise.withResolvers<void>();
        const asked = playServer(({ method }) =>
            method === 'POST'
                ? { page: all(), after: answer.promise }
                : { page: all() },
        );
        const releases = () =>
            asked.filter(({ method }) => method === 'POST').length;
        await show();

        await browser.getByRole('button', { name: /^Let it go on/ }).click();
        await browser.getByRole('textbox').fill('Looked at the list of rows');
        await press(browser.getByRole('button', { name: 'Delete them' }));
        await vi.waitFor(() => expect(releases()).toBe(1));

        answer.resolve();
        await expect
            .element(browser.getByRole('alertdialog'))
            .not.toBeInTheDocument();
        expect(releases()).toBe(1);
    },
);
