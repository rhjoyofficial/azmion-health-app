// The first Bangla view of the page with the sum, on a phone: a patient pays on a slow line, and the clock of the kept time runs. Weighed
// as page-weight.browser.test.tsx weighs the home page: the files of the production build, packed, with the fonts the browser fetched.
import { expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { payPage } from '@/kit/money/test-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import { kitCommands } from '@/kit/test/browser-setup';
import Pay from './pay';

/** Just over the first measured value: 549,237 on 28 Dec 2026. A later change that crosses it says why, or trims. */
const CEILING = 552_000;

it('weighs the first Bangla view of the page with the sum', async () => {
    await page.viewport(360, 780);
    await renderKitPage(<Pay {...payPage} />, { locale: 'bn' });
    await document.fonts.ready;
    const fonts = [
        ...new Set(
            performance
                .getEntriesByType('resource')
                .map((entry) => entry.name.split('?')[0]!.split('/').pop()!)
                .filter((name) => name.endsWith('.woff2')),
        ),
    ].sort();
    const weight = await kitCommands.pageWeight(
        'patient/payments/pay',
        'bn',
        fonts,
    );

    expect(weight.words).toContain('payments');
    // A signed-in page shares a few parts with the website; they stand in the frame, or the whole website would come along.
    expect.soft(weight.start.names).not.toContain('site');
    expect(weight.total.transfer).toBeLessThanOrEqual(CEILING);
});
