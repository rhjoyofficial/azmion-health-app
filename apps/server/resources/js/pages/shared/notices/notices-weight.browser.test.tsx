// The weight of the notice centre (NFR-03): the first Bangla view on a phone, measured as kit/test/page-weight.browser.test.tsx
// does, under the same ceiling. A file of its own: the fonts counted are those this one view fetched.
import { expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { centre, notice } from '@/kit/notices/samples';
import { renderKitPage } from '@/kit/test/browser-pages';
import { kitCommands } from '@/kit/test/browser-setup';
import PatientNotices from './patient';

vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));

it('stays under the ceiling of a page, and the live line is not in its start', async () => {
    await page.viewport(360, 780);
    await renderKitPage(
        <PatientNotices
            {...centre([
                notice(9, {
                    title: 'বুকিং নিশ্চিত হয়েছে',
                    body: 'আপনার সময় ঠিক করা হয়েছে।',
                    href: '/app/family',
                }),
                notice(8, { title: 'বুকিং বাতিল হয়েছে', body: null }),
            ])}
        />,
        {
            locale: 'bn',
            url: '/app/notices',
            props: {
                auth: {
                    user: { id: 'u', name: 'রহিমা বেগম' },
                    permissions: ['support.notifications.read_own'],
                },
                unreadNotices: 2,
            },
        },
    );
    await document.fonts.ready;
    const fonts = [
        ...new Set(
            performance
                .getEntriesByType('resource')
                .map((entry) => entry.name.split('?')[0]!.split('/').pop()!)
                .filter((name) => name.endsWith('.woff2')),
        ),
    ].sort();
    expect(fonts.some((name) => name.includes('bengali'))).toBe(true);

    const weight = await kitCommands.pageWeight(
        'shared/notices/patient',
        'bn',
        fonts,
    );
    await kitCommands.writeEvidence(
        'W15-notices-weight.json',
        `${JSON.stringify(weight, null, 4)}\n`,
        'utf8',
        'wp-09',
    );

    expect(weight.words).toContain('notices');
    expect(weight.start.holds).not.toContain('pusher-js');
    expect(weight.total.transfer).toBeLessThanOrEqual(680_000);
});
