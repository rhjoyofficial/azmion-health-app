// The papers of finance in the real browser (plan-WP-13 decision 36): nothing wider than a phone of 360 with text of 130 %, axe with
// the contrast rule on, targets of 44 px, and a picture of each to look at.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import type { FinancePapersPage } from '@/types/payment-pages';
import FinancePapers from './papers';

const look = {
    url: '/admin/money/papers',
    props: {
        auth: {
            user: { id: 'u', name: 'Rafiq Hasan' },
            permissions: ['payments.ledger.read'],
        },
    },
};
const file = (id: string) =>
    `/admin/money/papers/${id}?file=f1&expires=1&signature=s`;
const papers: FinancePapersPage = {
    papers: {
        data: [
            {
                number: 'CRN-2027-000002',
                kind: 'credit_note',
                totalTaka: 500,
                issuedAt: '2027-01-15T14:05:00Z',
                url: null,
            },
            {
                number: 'INV-2027-000001',
                kind: 'invoice',
                totalTaka: 12_345_678,
                issuedAt: '2027-01-15T06:05:00Z',
                url: file('p2'),
            },
            {
                number: 'RCT-2027-1000000',
                kind: 'receipt',
                totalTaka: 12_345_678,
                issuedAt: '2027-01-15T06:00:00Z',
                url: file('p1'),
            },
        ],
        meta: { limit: 20, has_more: true, next_cursor: 'next' },
    },
};
const none: FinancePapersPage = {
    papers: {
        data: [],
        meta: { limit: 20, has_more: false, next_cursor: null },
    },
};

/** Buttons and links of the page itself that are smaller than a finger. */
const tooSmall = () =>
    [
        ...document.querySelectorAll<HTMLElement>(
            'main button, main a[href], main select',
        ),
    ]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);

describe('the papers of finance', () => {
    it.each(
        combinations.flatMap((one) =>
            [360, 1440].map((width) => ({ ...one, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(<FinancePapers {...papers} />, {
            ...look,
            theme,
            locale,
        });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W13-papers-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(<FinancePapers {...papers} />, {
                ...look,
                locale,
                largeText: true,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
            expect(document.body.textContent).toContain(
                w(locale, 'papers.page.making'),
            );
            await shoot(`W13-papers-360-${locale}-text130.png`, 360, 'wp-09');
        },
    );

    it('says on a phone that there is none yet', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<FinancePapers {...none} />, {
            ...look,
            locale: 'bn',
            largeText: true,
        });

        expectFits(360);
        expect(document.body.textContent).toContain(
            w('bn', 'papers.page.empty'),
        );
        await shoot('W13-papers-none-360-bn-text130.png', 360, 'wp-09');
    });
});
