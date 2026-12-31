// No page about the patient's money ever shows the key of a word in place of the word: every state, reason, line and paper, in both
// languages, with only the word files these pages load (kit/test/area-words.ts).
import type { ReactElement } from 'react';
import { afterEach, beforeEach, describe, expect, it } from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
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
import { signedIn } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import type {
    MyPaymentState,
    PaperLink,
    PaymentStateAnswer,
    PriceLineKind,
    RefundStatus,
    WalletMoveKind,
    WalletOutFacts,
    WalletPayoutState,
} from '@/types/payment-pages';
import Dues from './dues';
import MyPayments from './index';
import Pay from './pay';
import MyPayment from './show';
import Wait from './wait';
import Wallet from './wallet';

const files = [
    ...new Set(
        Object.keys(import.meta.glob('../../../../../lang/json/*/en.json')).map(
            (path) => path.split('/').at(-2)!,
        ),
    ),
];
/** `payments.pay.title`, also with a part that was filled in. */
const KEY = new RegExp(`\\b(${files.join('|')})\\.[a-z0-9_]+(\\.[a-z0-9_]+)*`);

/** All that is seen or read out: the text, and the names and descriptions that stand in attributes. */
const said = () => [
    document.title,
    document.body.textContent ?? '',
    ...[...document.querySelectorAll('*')].flatMap((one) =>
        ['aria-label', 'title', 'placeholder', 'alt', 'aria-description'].map(
            (name) => one.getAttribute(name) ?? '',
        ),
    ),
];

/** `Record` makes the compiler ask for every value of the type. */
const allOf = <T extends string>(values: Record<T, true>) =>
    Object.keys(values) as T[];
const ends = allOf<PaymentStateAnswer['ends']>({
    asking: true,
    paid: true,
    failed: true,
    held: true,
    wrong_sum: true,
    unused: true,
    over: true,
});
const states = allOf<MyPaymentState>({
    under_way: true,
    held: true,
    unused: true,
    not_paid: true,
    paid: true,
    free: true,
    partially_refunded: true,
    refunded: true,
});
const statuses = allOf<RefundStatus>({
    requested: true,
    approved: true,
    initiated: true,
    succeeded: true,
    failed: true,
    rejected: true,
});
const kinds = allOf<PriceLineKind>({
    doctor_service: true,
    service_item: true,
    platform_fee: true,
    fee_difference: true,
    perk_discount: true,
    loyalty_discount: true,
    coupon_discount: true,
    token_discount: true,
    due: true,
    wallet: true,
});
const papers = allOf<PaperLink['kind']>({
    receipt: true,
    invoice: true,
    credit_note: true,
});
const moves = allOf<WalletMoveKind>({
    set_aside: true,
    came_back: true,
    paid: true,
    due_paid: true,
    difference_paid: true,
    difference_back: true,
    refund: true,
    gift: true,
    corrected: true,
    sent_out: true,
    out_came_back: true,
    other: true,
});
const outStates = allOf<WalletPayoutState>({
    requested: true,
    approved: true,
    initiated: true,
    paid: true,
    failed: true,
    refused: true,
    returned: true,
});
const whyNots = allOf<NonNullable<WalletOutFacts['whyNot']>>({
    empty: true,
    payout_runs: true,
    due_in_basket: true,
    dues_first: true,
});
const lines = kinds.map((kind) => ({ kind, taka: 100 }));
const over = '2027-01-15T06:10:00.000Z';

const cases: [string, ReactElement][] = [
    [
        'pay',
        <Pay
            key="1"
            {...payPage}
            isPractice
            withoutWallet={{ lines, to_pay_taka: 400 }}
        />,
    ],
    [
        'pay, one runs',
        <Pay key="2" {...payPage} running="this" runningUrl="/x" />,
    ],
    [
        'pay, an open amount is elsewhere',
        <Pay key="3" {...payPage} running="due" runningUrl="/x" stopUrl="/x" />,
    ],
    [
        'pay, an open amount is elsewhere and may not be seen',
        <Pay key="4" {...payPage} running="due" />,
    ],
    ['pay, somebody else pays', <Pay key="5" {...payPage} isPaidByAnother />],
    ['pay, paused', <Pay key="6" {...payPage} payUrl={null} />],
    ['pay, over', <Pay key="7" {...payPage} serverNow={over} />],
    ...ends.map((one): [string, ReactElement] => [
        `wait, ${one}`,
        <Wait
            key={one}
            {...waitPage}
            state={{ status: 'pending', ends: one }}
            payAgainUrl="/x"
        />,
    ]),
    [
        'the list',
        <MyPayments
            key="8"
            payments={{
                data: states.map((state) => ({
                    ...paymentRow,
                    id: state,
                    state,
                    backTaka: 100,
                })),
                meta: { limit: 20, has_more: true, next_cursor: 'x' },
            }}
        />,
    ],
    [
        'the empty list',
        <MyPayments
            key="9"
            payments={{
                data: [],
                meta: { limit: 20, has_more: false, next_cursor: null },
            }}
        />,
    ],
    [
        'one payment',
        <MyPayment
            key="10"
            {...paymentPage}
            lines={lines}
            refunds={statuses.map((status) => ({
                ...refundTrack,
                id: status,
                status,
                walletTaka: 100,
                nettedTaka: 50,
                doneAt: refundTrack.decidedAt,
                leavesAt: refundTrack.decidedAt,
                toWalletUrl: '/x',
            }))}
            papers={papers.map((kind) => ({ kind, number: 'N-1', url: '/x' }))}
            isPaperBeingMade
            refundAnswer="Yes."
        />,
    ],
    [
        'one payment, asked for',
        <MyPayment
            key="11"
            {...paymentPage}
            isRefundAsked
            askRefundUrl={null}
        />,
    ],
    ['an open amount', <Pay key="12" {...dueAlone} />],
    ['an open amount, over', <Pay key="13" {...dueAlone} serverNow={over} />],
    ['what is still to pay', <Dues key="14" {...duesPage} />],
    [
        'nothing to pay',
        <Dues key="15" {...duesPage} dues={{ ...duesPage.dues, data: [] }} />,
    ],
    [
        'the wallet',
        <Wallet
            key="16"
            {...walletPage}
            heldTaka={100}
            dues={duesPage.dues.data}
            out={{ ...walletPage.out, dueTaka: 290 }}
            payouts={outStates.map((state) => ({
                ...payoutRow,
                id: state,
                state,
                lastFour: state === 'initiated' ? null : '0123',
            }))}
            moves={{
                ...walletPage.moves,
                data: moves.map((what) => ({
                    id: what,
                    what,
                    taka: 10,
                    at: payoutRow.at,
                })),
            }}
        />,
    ],
    ...whyNots.map((whyNot): [string, ReactElement] => [
        `the wallet, ${whyNot}`,
        <Wallet
            key={whyNot}
            {...walletPage}
            out={{ ...walletPage.out, whyNot, askUrl: null }}
            moves={{ ...walletPage.moves, data: [] }}
        />,
    ]),
];

beforeEach(() => signedIn({}, '/app/payments'));
afterEach(forgetPayments);

describe.each(['bn', 'en'] as const)('in %s', (locale) => {
    it.each(cases)('%s: words and no keys', (_name, ui) => {
        renderKit(ui, { locale });

        expect(said().filter((text) => KEY.test(text))).toEqual([]);
    });
});

it('knows a key when it stands there', () => {
    expect('Look: payments.pay.title').toMatch(KEY);
    expect('booking.mode.video').toMatch(KEY);
    expect('You pay now 550৳. Go on.').not.toMatch(KEY);
});
