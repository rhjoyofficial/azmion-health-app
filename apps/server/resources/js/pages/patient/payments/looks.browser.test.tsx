// The payment pages in a real browser: they fit a 360 px phone in Bangla with large text, pass every rule of axe in Light and Night, and
// everything to press is at least 44 px high (WCAG 2.2, spec/06).
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import {
    dueAlone,
    duesPage,
    payPage,
    paymentPage,
    paymentRow,
    payoutRow,
    refundTrack,
    waitPage,
    walletPage,
} from '@/kit/money/test-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import Dues from './dues';
import MyPayments from './index';
import Pay from './pay';
import MyPayment from './show';
import Wait from './wait';
import Wallet from './wallet';

const signedInProps = {
    auth: { user: { id: 'u1', name: 'Rahima' }, permissions: [] },
};
const NAME = 'নুসরাত জাহান তাসনিম মীম';
const row = { ...paymentRow, totalTaka: 1_234_567, backTaka: 1_000_000 };

const cases: [string, ReactElement][] = [
    ['pay', <Pay key="1" {...payPage} barName={NAME} isPractice />],
    [
        'pay, one runs',
        <Pay key="2" {...payPage} running="this" runningUrl="/x" />,
    ],
    [
        'pay, an open amount is elsewhere',
        <Pay key="3" {...payPage} running="due" runningUrl="/x" stopUrl="/x" />,
    ],
    [
        'pay, with a code and tokens',
        <Pay
            key="d1"
            {...payPage}
            withWallet={null}
            withoutWallet={{
                lines: [
                    ...payPage.withoutWallet.lines,
                    { kind: 'coupon_discount', taka: -50 },
                    { kind: 'token_discount', taka: -100 },
                ],
                to_pay_taka: 400,
            }}
            discount={{
                url: '/x',
                takesCodes: true,
                code: 'OPENINGOFFERWINTER2027',
                codeTaka: 50,
                usesTokens: true,
                mostTokenTaka: 100,
                mostTokens: 12000,
                freeTokens: 13300,
                firstEnd: { at: '2027-02-28T17:59:59Z', tokens: 300 },
            }}
        />,
    ],
    [
        'pay, a code can be typed',
        <Pay
            key="d2"
            {...payPage}
            withWallet={null}
            discount={{
                url: '/x',
                takesCodes: true,
                code: null,
                codeTaka: 0,
                usesTokens: false,
                mostTokenTaka: 100,
                mostTokens: 12000,
                freeTokens: 13300,
                firstEnd: { at: '2027-02-28T17:59:59Z', tokens: 300 },
            }}
        />,
    ],
    ['pay, somebody else pays', <Pay key="4" {...payPage} isPaidByAnother />],
    ['pay, paused', <Pay key="5" {...payPage} payUrl={null} />],
    [
        'pay, over',
        <Pay key="6" {...payPage} serverNow="2027-01-15T06:10:00.000Z" />,
    ],
    ['wait', <Wait key="7" {...waitPage} />],
    [
        'wait, failed',
        <Wait
            key="8"
            {...waitPage}
            state={{ status: 'failed', ends: 'failed' }}
            payAgainUrl="/x"
        />,
    ],
    [
        'wait, held',
        <Wait
            key="9"
            {...waitPage}
            state={{ status: 'on_hold', ends: 'held' }}
        />,
    ],
    [
        'wait, another sum',
        <Wait
            key="9b"
            {...waitPage}
            state={{ status: 'on_hold', ends: 'wrong_sum' }}
            payAgainUrl="/x"
        />,
    ],
    [
        'list',
        <MyPayments
            key="10"
            payments={{
                data: [
                    { ...row, state: 'partially_refunded' },
                    { ...paymentRow, id: 'c2', state: 'under_way' },
                ],
                meta: { limit: 20, has_more: true, next_cursor: 'x' },
            }}
        />,
    ],
    [
        'one payment',
        <MyPayment
            key="11"
            {...paymentPage}
            payment={{ ...row, state: 'refunded' }}
            refunds={[
                { ...refundTrack, status: 'requested' },
                {
                    ...refundTrack,
                    id: 'r2',
                    status: 'approved',
                    walletTaka: 100,
                    nettedTaka: 50,
                    leavesAt: refundTrack.decidedAt,
                    toWalletUrl: '/x',
                },
                {
                    ...refundTrack,
                    id: 'r3',
                    status: 'succeeded',
                    doneAt: refundTrack.decidedAt,
                },
            ]}
            papers={[
                { kind: 'receipt', number: 'R-2027-000001', url: '/x' },
                { kind: 'credit_note', number: 'C-2027-000001', url: '/x' },
            ]}
            isPaperBeingMade
            refundAnswer={'পরামর্শটি হয়েছে, তাই টাকা ফেরত হবে না।'.repeat(3)}
        />,
    ],
    ['an open amount', <Pay key="12" {...dueAlone} />],
    [
        'an open amount that is looked at',
        <Pay key="16" {...dueAlone} checkedUntil="2027-01-16T06:00:00Z" />,
    ],
    ['what is still to pay', <Dues key="13" {...duesPage} barName={NAME} />],
    [
        'the wallet',
        <Wallet
            key="14"
            {...walletPage}
            freeTaka={1_234_567}
            heldTaka={1_000_000}
            dues={duesPage.dues.data}
            out={{ ...walletPage.out, dueTaka: 290 }}
            payouts={[
                { ...payoutRow, taka: 1_234_567 },
                {
                    ...payoutRow,
                    id: 'w2',
                    state: 'refused',
                    lastFour: null,
                    paidAfter: null,
                    stopUrl: null,
                },
            ]}
        />,
    ],
    [
        'the wallet, nothing can leave',
        <Wallet
            key="15"
            {...walletPage}
            out={{ ...walletPage.out, whyNot: 'dues_first', askUrl: null }}
            moves={{ ...walletPage.moves, data: [] }}
        />,
    ],
];

const tooSmall = () =>
    [
        ...document.querySelectorAll<HTMLElement>(
            'main button, main a[href], main textarea',
        ),
    ]
        .filter((one) => one.getClientRects().length > 0)
        // The kit gives the row of a switch the height, and its words press it too.
        .map((one) =>
            one.matches('[role=switch]') ? (one.parentElement ?? one) : one,
        )
        .filter((one) => one.getBoundingClientRect().height < 44)
        .map((one) => one.textContent);

describe('the payment pages', () => {
    it.each(cases)(
        '%s: fits 360 px in Bangla with large text, in Night, with every rule of axe',
        async (_name, ui) => {
            await page.viewport(360, 800);
            await renderKitPage(ui, {
                locale: 'bn',
                largeText: true,
                theme: 'dark',
                props: signedInProps,
            });
            await expect
                .poll(() => getComputedStyle(document.documentElement).fontSize)
                .toBe('20.8px');
            expectFits(360);
            expect(tooSmall()).toEqual([]);
            await expectNoAxeViolationsAll();
        },
    );

    it.each(cases)(
        '%s: fits 1440 px in English, in Light, with every rule of axe',
        async (_name, ui) => {
            await page.viewport(1440, 900);
            await renderKitPage(ui, { props: signedInProps });
            expectFits(1440);
            expect(tooSmall()).toEqual([]);
            await expectNoAxeViolationsAll();
        },
    );
});
