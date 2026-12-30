// The office and the calls in a real browser (plan-WP-16, routes of the office): the day, one consult with its numbers, and what waits for
// an answer. Nothing is wider than a phone of 360 with text of 130 %, axe runs with the contrast rule, targets are 44 px high.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import { w } from '@/kit/test/lang-words';
import OfficeConsults from './index';
import { consultPage, consultRow, consultsPage, waitingRow } from './samples';
import OfficeConsult from './show';
import OfficeWaiting from './waiting';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};
const doctorName = 'অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন';
const waiting = (
    <OfficeWaiting
        waiting={[
            { ...waitingRow, doctorName },
            {
                ...waitingRow,
                id: 'c2',
                why: 'unjudged',
                number: 'BK-2701-000200',
                isLate: false,
                statement: null,
                answerUrl: null,
            },
        ]}
        hasMore
        asked="c1"
    />
);

const pages: Record<string, { url: string; node: ReactElement }> = {
    day: {
        url: '/admin/consults',
        node: (
            <OfficeConsults
                {...consultsPage([
                    { ...consultRow, doctorName },
                    {
                        ...consultRow,
                        number: 'BK-2701-000124',
                        url: '/admin/consults/c2/call',
                        waitsForOffice: false,
                        hasTried: false,
                    },
                ])}
            />
        ),
    },
    one: {
        url: '/admin/consults/c1/call',
        node: <OfficeConsult {...consultPage} doctorName={doctorName} />,
    },
    waiting: { url: '/admin/consults/waiting', node: waiting },
};

describe.each(Object.entries(pages))(
    'the calls for the office, %s',
    (name, { url, node }) => {
        it.each(
            combinations.flatMap((look) =>
                [360, 1440].map((width) => ({ ...look, width })),
            ),
        )('$theme, $locale, $width', async ({ theme, locale, width }) => {
            await page.viewport(width, 900);
            await renderKitPage(node, { theme, locale, url, props });

            expectFits(width);
            await expectNoAxeViolationsAll();
            await shoot(
                `W16-office-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        });

        it.each(['bn', 'en'] as const)(
            '%s: fits 360 with large text (130), targets for a finger',
            async (locale) => {
                await page.viewport(360, 800);
                await renderKitPage(node, {
                    locale,
                    url,
                    props,
                    largeText: true,
                });

                expectFits(360);
                expect(tooSmall()).toEqual([]);
            },
        );
    },
);

it.each(combinations)(
    'the answer "not enough" on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(waiting, {
            theme,
            locale,
            url: '/admin/consults/waiting',
            props,
        });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'call_office.outcome.not_enough'),
            }),
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        expect(tooSmall()).toEqual([]);
        await expectNoAxeViolationsAll();
        await shoot(
            `W16-office-answer-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);
