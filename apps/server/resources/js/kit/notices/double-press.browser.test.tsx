// Two very quick presses on "Load more" are one question (plan-WP-15 decision 16). With the real button, the real client of Inertia and
// a real browser: only there a second press can come before the page is drawn anew.
import { afterAll, expect, it, vi } from 'vite-plus/test';
import { page as browser } from 'vite-plus/test/browser/context';
import { QUICK } from '@/kit/test/browser-presses';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { NoticesPage } from '@/types/notices-pages';
import { NoticeCentre } from './notice-centre';
import { centre, pageOf, rowsOf } from './samples';

vi.unmock('@inertiajs/react');
vi.mock('@/lib/echo', () => ({ useEcho: () => {} }));

const NOTICES = '/app/notices';
const startUrl = window.location.href;
const first = () =>
    serverPage(
        'notices',
        NOTICES,
        centre(rowsOf(9, 8), { list: pageOf(rowsOf(9, 8), 'c8') }),
    );
let isStarted = false;

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

it.each(Object.entries(QUICK))(
    'asks once for older notices, %s',
    async (_name, press) => {
        const answer = Promise.withResolvers<void>();
        let older = 0;
        playServer((_asked, headers) => {
            const isOlder = headers['x-inertia-partial-data'] === 'list';
            older += isOlder ? 1 : 0;

            return {
                page: isOlder
                    ? serverPage(
                          'notices',
                          NOTICES,
                          centre([], { list: pageOf(rowsOf(7, 6)) }),
                      )
                    : first(),
                after: isOlder ? answer.promise : undefined,
            };
        });

        if (isStarted) {
            await openPage(NOTICES);
        } else {
            isStarted = true;
            await startApp(
                {
                    notices: (props: NoticesPage) => (
                        <NoticeCentre {...props} />
                    ),
                },
                first(),
            );
        }

        const more = browser.getByRole('button', { name: 'Load more' });
        await expect.element(more).toBeVisible();
        await press(more);
        await expect.element(more).toHaveAttribute('aria-disabled', 'true');
        // And one more while it is on its way.
        await press(more);
        expect(older).toBe(1);

        answer.resolve();
        await expect
            .element(browser.getByRole('heading', { name: 'Notice 6' }))
            .toBeVisible();
        expect(older).toBe(1);
        expect(document.querySelectorAll('article')).toHaveLength(4);
    },
);
