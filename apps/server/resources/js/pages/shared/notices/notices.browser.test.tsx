// The notice centre in the real browser (WP-15a, plan-WP-15 decision 16): nothing wider than a phone of 360 with text of 130 %, axe
// with the contrast rule on, targets of 44 px, the weight of the page without the live line, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { centre, notice, pageOf } from '@/kit/notices/samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import type { NoticesPage } from '@/types/notices-pages';
import type { Locale } from '@/types/ui-kit';
import AdminNotices from './admin';
import ConsoleNotices from './console';
import PatientNotices from './patient';

vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));

/** The words of NotificationTemplateSeeder, and one title that is longer than any of them. */
const WORDS: Record<Locale, [string, string | null][]> = {
    en: [
        [
            'Booking confirmed',
            'Your time with Dr Selina Parvin is set for 17 January 2027 at 9:00 AM.',
        ],
        [
            'The doctor cannot come at this time',
            'Dr Selina Parvin cannot be there on 17 January 2027 at 9:00 AM. Open the booking to choose another time, or cancel and get everything back.',
        ],
        ['Booking cancelled', null],
        ['Papers were shared', 'Papers of the health record were shared.'],
    ],
    bn: [
        [
            'বুকিং নিশ্চিত হয়েছে',
            'ডা. সেলিনা পারভীনের সাথে ১৭ জানুয়ারি ২০২৭ তারিখ সকাল ৯:০০টায় আপনার সময় ঠিক করা হয়েছে।',
        ],
        [
            'ডাক্তার এই সময়ে থাকতে পারছেন না',
            'ডা. সেলিনা পারভীন ১৭ জানুয়ারি ২০২৭ তারিখ সকাল ৯:০০টায় থাকতে পারবেন না। বুকিং খুলে আরেকটি সময় বেছে নিন, অথবা বাতিল করে পুরো টাকা ফেরত নিন।',
        ],
        ['বুকিং বাতিল হয়েছে', null],
        ['কাগজ শেয়ার করা হয়েছে', 'স্বাস্থ্য রেকর্ড থেকে কাগজ শেয়ার করা হয়েছে।'],
    ],
};

const filled = (locale: Locale): NoticesPage => {
    const rows = WORDS[locale].map(([title, body], index) =>
        notice(40 - index, {
            title,
            body,
            href: index < 2 ? '/app/family' : null,
            isRead: index > 1,
        }),
    );

    return centre(rows, { list: pageOf(rows, 'c1'), unread: 100 });
};

const frames: Record<string, (props: NoticesPage) => ReactElement> = {
    app: (props) => <PatientNotices {...props} />,
    console: (props) => <ConsoleNotices {...props} />,
    admin: (props) => <AdminNotices {...props} />,
};

const shared = {
    auth: {
        user: { id: 'u', name: 'Rahima Begum' },
        permissions: ['support.notifications.read_own'],
    },
    unreadNotices: 100,
};

/** Buttons and links of the page itself that are smaller than a finger. */
const tooSmall = () =>
    [...document.querySelectorAll<HTMLElement>('main button, main a[href]')]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);

describe.each(Object.entries(frames))('%s', (surface, frame) => {
    const url = `/${surface}/notices`;

    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(frame(filled(locale)), {
            theme,
            locale,
            url,
            props: shared,
        });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W15-notices-${surface}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(frame(filled(locale)), {
                locale,
                url,
                props: shared,
                largeText: true,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
            await shoot(
                `W15-notices-${surface}-360-${locale}-text130.png`,
                360,
                'wp-09',
            );
        },
    );
});

it('looks kind when there is nothing', async () => {
    await page.viewport(360, 800);
    await renderKitPage(frames.app!(centre([])), {
        locale: 'bn',
        url: '/app/notices',
        props: { ...shared, unreadNotices: undefined },
    });

    expectFits(360);
    await expectNoAxeViolationsAll();
    await shoot('W15-notices-app-360-bn-empty.png', 360, 'wp-09');
});

it('stays under the ceiling of a page, and the live line is not in its start', async () => {
    // The ceiling of kit/test/page-weight.browser.test.tsx; its six font files are the whole Bangla set.
    const fonts = [
        ...new Set(
            performance
                .getEntriesByType('resource')
                .map((entry) => entry.name.split('?')[0]!.split('/').pop()!)
                .filter((name) => name.endsWith('.woff2')),
        ),
    ].sort();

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
