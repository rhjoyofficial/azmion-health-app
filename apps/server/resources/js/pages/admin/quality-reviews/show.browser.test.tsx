// A quality review on a phone of 360 with large text (plan-WP-16 decision 38), with the way to the form of the booking shut and open.
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import { w } from '@/kit/test/lang-words';
import QualityReview from './show';

describe.each(['bn', 'en'] as const)('a quality review, %s', (locale) => {
    it('fits 360 with large text, also with the form asked for', async () => {
        await page.viewport(360, 800);
        await renderKitPage(
            <QualityReview
                reviewId="v1"
                day="2027-01-14"
                doctor="অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন"
                startedAt="2027-01-14T10:00:00Z"
                questions={['Did the doctor listen?', 'Was the advice clear?']}
                answers={null}
                points={null}
                remark={null}
                isDone={false}
                form={{
                    url: '/admin/bookings/b1/form',
                    reasonMin: 20,
                    reasonMax: 500,
                }}
                urls={{
                    save: '/admin/quality-reviews/v1',
                    open: null,
                    close: null,
                    aids: '/admin/consults/n1/ai',
                    list: '/admin/quality-reviews',
                }}
            />,
            {
                locale,
                url: '/admin/quality-reviews/v1',
                props: {
                    auth: {
                        user: { id: 'u', name: 'Lina Lead' },
                        permissions: [],
                    },
                },
                largeText: true,
            },
        );
        expectFits(360);
        expect(tooSmall()).toEqual([]);

        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'recording_office.reviews.form'),
            }),
        );
        await expect
            .element(
                page.getByRole('button', {
                    name: w(locale, 'duty_desk.form.read'),
                }),
            )
            .toBeVisible();
        expectFits(360);
        expect(tooSmall()).toEqual([]);
        await expectNoAxeViolationsAll();
    });
});
