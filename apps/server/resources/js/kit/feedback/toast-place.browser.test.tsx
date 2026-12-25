// Where a toast stands (browser walk N19): on a phone the main button of a form is at the bottom, so the toast is at the
// top, under the bar of the page; on a wide screen it stays at the bottom.
import { afterEach, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { toast } from './toast';

afterEach(() => {
    toast.dismiss();
});

it.each([
    [360, 'top'],
    [700, 'top'],
    [1280, 'bottom'],
] as const)('%i wide: %s', async (width, place) => {
    await page.viewport(width, 740);
    await renderKitPage(<p>page</p>);
    toast.success('Saved');
    const card = page.getByTestId('kit-toast');
    await expect.element(card).toBeVisible();

    const top = () => card.element().getBoundingClientRect().top;
    if (place === 'top') {
        // This page has no bar; toast-under-bar.browser.test.tsx looks at the pages with one.
        await expect.poll(top).toBeGreaterThanOrEqual(8);
        expect(card.element().getBoundingClientRect().bottom).toBeLessThan(250);
    } else {
        await expect.poll(top).toBeGreaterThan(600);
    }
});
