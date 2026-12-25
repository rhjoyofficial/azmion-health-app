// A toast on a phone begins under the real bar of the page (walk of WP-11, P2). The bar is higher than
// it looks in the code: the title has a line of its own, a long one two, and on the admin panel the
// strip "SAMPLE DATA" stands above it until the page is scrolled.
import type { ReactElement } from 'react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { renderKitPage } from '@/kit/test/browser-pages';
import { Sheet } from './sheet';
import { toast } from './toast';

const auth = {
    user: { id: 'u1', name: 'Sadia Islam' },
    permissions: [],
};

const long = 'Weekly plan and extra hours of Dr. Sadia Islam Chowdhury';

const box = (selector: string) =>
    document.querySelector(selector)!.getBoundingClientRect();
const toastBox = () => box('[data-testid="kit-toast"]');
/** How far under the bar the toast begins, once it stands still. */
const gap = () => toastBox().top - box('header').bottom;

async function expectUnderBar() {
    await expect.poll(gap).toBeGreaterThanOrEqual(4);
    await expect.poll(gap).toBeLessThanOrEqual(16);
    expect(toastBox().top).toBeGreaterThanOrEqual(box('h1').bottom);
}

const work = (
    surface: 'console' | 'admin' | 'patient_web',
    title: string,
    sheet = false,
): ReactElement => (
    <AuthWorkArea surface={surface} title={title} activeKey="home">
        <div className="flex min-h-[1600px] flex-col">
            <p>Page</p>
        </div>
        <button type="button" className="fixed inset-x-4 bottom-4 h-12">
            Save
        </button>
        <Sheet open={sheet} onOpenChange={() => {}} title="Change the time">
            <div className="h-[1200px]" />
        </Sheet>
    </AuthWorkArea>
);

afterEach(() => {
    toast.dismiss();
    window.scrollTo(0, 0);
});

describe('a toast on a phone', () => {
    it.each(
        (
            [
                ['console', false],
                ['patient_web', false],
                ['admin', false],
                ['admin', true],
            ] as const
        ).flatMap(([surface, strip]) =>
            ['Security', long].flatMap((title) =>
                [false, true].map((largeText) => ({
                    surface,
                    strip,
                    title,
                    largeText,
                    name: `${surface}${strip ? ' with the strip' : ''}, ${title === long ? 'long' : 'short'} title, ${largeText ? '130' : '100'} %`,
                })),
            ),
        ),
    )(
        'begins under the bar: $name',
        async ({ surface, strip, title, largeText }) => {
            await page.viewport(360, 740);
            await renderKitPage(work(surface, title), {
                largeText,
                props: { auth, sampleMode: strip },
            });
            expect(
                document.querySelector('[data-sample-ribbon]') !== null,
            ).toBe(strip);
            toast.success('Your weekly plan is saved.');
            await expect.element(page.getByTestId('kit-toast')).toBeVisible();

            await expectUnderBar();
            expect(toastBox().bottom).toBeLessThan(box('.fixed.h-12').top);
        },
    );

    it('stays under the bar when the page is scrolled and the strip goes away', async () => {
        await page.viewport(360, 740);
        await renderKitPage(work('admin', 'Security'), {
            props: { auth, sampleMode: true },
        });
        toast.success('Saved');
        await expect.element(page.getByTestId('kit-toast')).toBeVisible();
        const before = box('header').bottom;
        window.scrollTo(0, 400);
        await expect.poll(() => box('header').bottom).toBeLessThan(before - 10);

        await expectUnderBar();
    });

    it('goes under the bar of the next page, when that one is higher', async () => {
        await page.viewport(360, 740);
        const props = { auth };
        const view = await renderKitPage(work('console', 'Security'), {
            props,
        });
        toast.success('Saved');
        await expectUnderBar();
        view.unmount();
        await renderKitPage(work('console', long), { props });
        toast.success('Saved again');

        await expectUnderBar();
    });

    it('leaves the title of an open sheet free', async () => {
        await page.viewport(360, 740);
        await renderKitPage(work('console', 'Security', true), {
            props: { auth },
        });
        toast.success('Your weekly plan is saved.');
        await expect.element(page.getByTestId('kit-toast')).toBeVisible();

        await expect
            .poll(() => box('[role="dialog"] h2').top - toastBox().bottom)
            .toBeGreaterThanOrEqual(0);
        expect(toastBox().top).toBeGreaterThanOrEqual(0);
    });

    it('stands at the top edge where a page has no bar', async () => {
        await page.viewport(360, 740);
        await renderKitPage(<p>page</p>);
        toast.success('Saved');
        await expect.element(page.getByTestId('kit-toast')).toBeVisible();

        await expect.poll(() => toastBox().top).toBeLessThanOrEqual(24);
        await expect.poll(() => toastBox().top).toBeGreaterThanOrEqual(8);
    });
});
