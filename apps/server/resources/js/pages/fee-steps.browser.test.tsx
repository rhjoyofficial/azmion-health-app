// The steps about fees done by hand in a real browser (plan-WP-11 decisions 26 to 30): a doctor offers and answers, staff
// set a price and answer, on a phone of 360 and on a desk, in bn and en, with the digits a person types in that language.
// The clicks are real ones: a button that is covered or outside the window can not be pressed. What each page looks like in
// Light and Night stands in fees.browser.test.tsx.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { applyDigits, formatMoney } from '@/kit/i18n/format';
import { AdminPage } from '@/kit/layouts/admin-page';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import {
    doctorPage,
    feesTab,
    offerStep,
    ownOffers,
    talk,
    waitingFee,
} from '@/kit/test/fee-fixtures';
import { pressByHand } from '@/kit/test/browser-hand';
import { like, w } from '@/kit/test/lang-words';
import FeesTab from '@/pages/admin/doctors/tabs/fees';
import FeeOffers from '@/pages/console/fee-offers/index';
import type { Locale } from '@/types/ui-kit';

/** Where a window has just stood, a press within half a second is no press. */
const clickByHand = (element: Element) =>
    pressByHand(page.elementLocator(element));

// A vi.fn() of the test setup: no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;

const tab = (data: Partial<typeof feesTab>) => (
    <AdminPage title="Dr. Karim Uddin">
        <FeesTab data={{ ...feesTab, ...data }} page={doctorPage()} />
    </AdminPage>
);

/** The doctor asked for 900 and staff have to answer. */
const askedByDoctor = tab({
    threads: [
        {
            ...talk,
            steps: [
                offerStep({
                    madeBy: 'doctor',
                    feeTaka: 900,
                    appliesFrom: null,
                    note: null,
                }),
            ],
        },
    ],
    actions: {
        ...feesTab.actions,
        answerOffer: {
            url: '/admin/doctors/d-1/fee-offers/o-1/answer',
            stepUp: true,
        },
        withdrawOffer: null,
    },
});

const looks = [360, 1440].flatMap((width) =>
    (['bn', 'en'] as const).map((locale) => ({ width, locale })),
);

describe.each(looks)('$width wide, $locale', ({ width, locale }) => {
    const digits = locale === 'bn' ? 'bangla' : 'latin';
    const typed = (text: string) => applyDigits(text, digits);
    const money = (taka: number) =>
        formatMoney(taka, { digits, grouping: 'lakh' });
    const field = (key: string) => page.getByLabelText(like(locale, key));

    const press = async (key: string, values = {}) =>
        pressByHand(
            page.getByRole('button', {
                name: w(locale, key, values),
                exact: true,
            }),
        );

    const open = async (element: ReactElement, url: string) => {
        await page.viewport(width, width === 360 ? 740 : 900);
        await renderKitPage(element, {
            locale: locale as Locale,
            url,
            props: {
                auth: {
                    user: { id: 'u1', name: 'Morium Khatun' },
                    permissions: [],
                },
            },
        });
    };

    /** The open sheet or question fits, passes axe, and its last button can be pressed without a scroll. */
    const expectSound = async (
        role: 'dialog' | 'alertdialog',
        last: string,
    ) => {
        const box = await screen.findByRole(role);
        expectFits(width);
        await expectNoAxeViolationsAll();
        const { left, top, right, bottom } = within(box)
            .getByRole('button', { name: last })
            .getBoundingClientRect();
        expect(top).toBeGreaterThanOrEqual(0);
        expect(bottom).toBeLessThanOrEqual(window.innerHeight);
        const hit = document.elementFromPoint(
            (left + right) / 2,
            (top + bottom) / 2,
        );
        expect(box.contains(hit)).toBe(true);
    };

    const sent = () => post.mock.calls.at(-1)?.slice(0, 2);

    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('a doctor makes the first offer', async () => {
        await open(
            <FeeOffers
                {...ownOffers}
                threads={[]}
                actions={{
                    propose: '/console/fee-offers',
                    answer: null,
                    withdraw: null,
                }}
            />,
            '/console/fee-offers',
        );
        await press('fees.offers.make');
        await userEvent.selectOptions(field('fees.field.mode'), 'audio');
        await userEvent.fill(field('fees.field.amount'), typed('500'));
        await expectSound('dialog', w(locale, 'fees.offers.send'));
        await press('fees.offers.send');

        expect(sent()).toEqual([
            '/console/fee-offers',
            { mode: 'audio', fee_taka: 500 },
        ]);
    });

    it('a doctor says yes, names another amount, says no', async () => {
        await open(<FeeOffers {...ownOffers} />, '/console/fee-offers');
        const url = '/console/fee-offers/o-1/answer';

        await press('fees.offers.accept', { amount: money(600) });
        await expectSound('alertdialog', w(locale, 'fees.offers.accept_now'));
        expect(post).not.toHaveBeenCalled();
        await press('fees.offers.accept_now');
        expect(sent()).toEqual([url, { answer: 'accept' }]);
        post.mock.calls.at(-1)?.[2]?.onSuccess?.({} as never);
        post.mock.calls.at(-1)?.[2]?.onFinish?.({} as never);
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();

        await press('fees.offers.counter');
        await userEvent.fill(field('fees.field.amount'), typed('800'));
        await expectSound('dialog', w(locale, 'fees.offers.send'));
        await press('fees.offers.send');
        expect(sent()).toEqual([url, { answer: 'counter', fee_taka: 800 }]);
        post.mock.calls.at(-1)?.[2]?.onSuccess?.({} as never);
        await expect.poll(() => screen.queryByRole('dialog')).toBeNull();

        await press('fees.offers.decline');
        const question = await screen.findByRole('alertdialog');
        await expectSound('alertdialog', w(locale, 'fees.offers.decline'));
        await clickByHand(
            within(question).getByRole('button', {
                name: w(locale, 'fees.offers.decline'),
            }),
        );
        expect(sent()).toEqual([url, { answer: 'decline' }]);
    });

    it('staff set a price from a day on', async () => {
        await open(tab({}), '/admin/doctors/d-1');
        await press('fees.set_of', {
            name: feesTab.specialities[0].name[locale],
        });
        await userEvent.fill(field('fees.field.amount'), typed('1250'));
        await userEvent.fill(field('fees.field.day'), typed('01/02/2027'));
        await userEvent.fill(field('admin_common.reason.label'), 'Agreed');
        await expectSound('dialog', w(locale, 'fees.save'));
        await press('fees.save');

        expect(sent()).toEqual([
            '/admin/doctors/d-1/fees',
            {
                speciality_id: 's-heart',
                booking_kind: 'scheduled',
                mode: 'video',
                fee_taka: 1250,
                starts_on: '2027-02-01',
                reason: 'Agreed',
            },
        ]);
    });

    it('staff answer the doctor with a yes that has a day and a reason', async () => {
        await open(askedByDoctor, '/admin/doctors/d-1');
        await press('fees.offers.accept', { amount: money(900) });
        await userEvent.fill(field('fees.field.day'), typed('01/02/2027'));
        await userEvent.fill(field('feedback.confirm.reason_label'), 'Fair');
        await expectSound('alertdialog', w(locale, 'fees.offers.accept_now'));
        await press('fees.offers.accept_now');

        expect(sent()).toEqual([
            '/admin/doctors/d-1/fee-offers/o-1/answer',
            { answer: 'accept', applies_from: '2027-02-01', reason: 'Fair' },
        ]);
    });

    it('the table of prices is read whole, without a scroll to the side', async () => {
        const [heart] = feesTab.specialities;
        await open(
            tab({
                specialities: [
                    {
                        ...heart,
                        ownFees: [
                            { ...heart.ownFees[0], feeTaka: 20000 },
                            waitingFee,
                        ],
                    },
                ],
            }),
            '/admin/doctors/d-1',
        );
        const table = screen.getByRole('table');
        const frame = table.parentElement!;

        expect(table).toHaveTextContent(money(20000));
        expect(table).toHaveTextContent(money(1100));
        expect(table).toHaveTextContent(money(1800));
        expect(frame.scrollWidth).toBeLessThanOrEqual(frame.clientWidth);
        for (const cell of table.querySelectorAll('th, td')) {
            expect(cell.scrollWidth).toBeLessThanOrEqual(cell.clientWidth);
        }
    });
});
