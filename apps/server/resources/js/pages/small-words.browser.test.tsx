// Sentences that were missing (walk of 2 January, findings 60 to 71) in the real browser: nothing wider than a phone of 360 with text of
// 130 %, targets for a finger, axe with the contrast rule on, in both languages.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { payPage } from '@/kit/money/test-fixtures';
import { verifiedMove } from '@/kit/test/accounts-admin';
import { pageOf } from '@/kit/test/admin';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, tooSmall } from '@/kit/test/browser-shots';
import { like, w } from '@/kit/test/lang-words';
import PhoneMove from './admin/accounts/phone-move';
import LegalHolds from './admin/legal-holds';
import Batch from './admin/money/batch';
import FinancePayment from './admin/money/payment';
import { batch, wasPaid, withdrawals } from './admin/money/payout-samples';
import { onePayment, twice } from './admin/money/samples';
import Withdrawals from './admin/money/withdrawals';
import ForgotPin from './patient/auth/forgot-pin';
import Pay from './patient/payments/pay';

const props = {
    auth: {
        user: { id: 'u', name: 'Rafiq Hasan' },
        permissions: [
            'foundation.legal_holds.manage',
            'accounts.phone_move.approve',
            'payments.ledger.read',
            'payments.refunds.issue',
            'payments.withdrawals.decide',
            'payments.payout_runs.create',
        ],
    },
};

const pages: Record<string, { url: string; node: ReactElement; says: string }> =
    {
        'a line that waits': {
            url: '/admin/money/batches/b',
            node: (
                <Batch
                    {...batch}
                    items={[
                        {
                            ...wasPaid,
                            returnedUrl: null,
                            waitsSince: '2027-01-17T06:00:00Z',
                        },
                    ]}
                />
            ),
            says: 'money_office.batch.waits_since',
        },
        'a second payment': {
            url: '/admin/money/payments/p',
            node: <FinancePayment {...onePayment} payment={twice} />,
            says: 'money_office.hand.of_the_first',
        },
        'a move for an admin': {
            url: '/admin/phone-moves/m1',
            node: (
                <PhoneMove
                    {...verifiedMove}
                    move={{
                        ...verifiedMove.move,
                        needsAdmin: true,
                        otherClaims: 1,
                        viewerMayApprove: false,
                    }}
                    actions={{ ...verifiedMove.actions, approve: null }}
                />
            ),
            says: 'accounts.admin.move.before.admin_claims',
        },
        'a new PIN after the sign-in': {
            url: '/app/pin/forgot',
            node: (
                <ForgotPin
                    step="phone"
                    phoneMasked={null}
                    codeLength={6}
                    pinLength={6}
                    resendAfterSeconds={0}
                    problem={{ code: 'pin_reset_required', minutes: null }}
                    devMessagesUrl={null}
                    actions={{
                        sendCode: '/app/pin/forgot/code',
                        verifyCode: '/app/pin/forgot/verify',
                        setPin: '/app/pin/forgot/pin',
                        signIn: '/app/sign-in',
                    }}
                />
            ),
            says: 'auth.forgot.sent_here',
        },
        'twelve hours to pay': {
            url: '/app/pay',
            node: (
                <Pay
                    {...payPage}
                    walletTaka={0}
                    withWallet={null}
                    serverNow="2027-01-15T06:00:00.000Z"
                    payBy="2027-01-15T17:30:00Z"
                />
            ),
            says: 'booking_steps.clock.until',
        },
    };

describe.each(['bn', 'en'] as const)('at 360 with large text, %s', (locale) => {
    const open = async (node: ReactElement, url: string) => {
        await page.viewport(360, 800);
        await renderKitPage(node, { locale, url, props, largeText: true });
    };
    const check = async () => {
        expectFits(360);
        expect(tooSmall()).toEqual([]);
        await expectNoAxeViolationsAll();
    };

    it.each(Object.entries(pages))('%s', async (_name, { node, url, says }) => {
        await open(node, url);

        for (const part of w(locale, says).split(/\{\w+\}/)) {
            expect(document.body.textContent).toContain(part.trim());
        }
        await check();
    });

    it('a phone number in the place of a person ID', async () => {
        await open(
            <LegalHolds
                holds={pageOf([])}
                actions={{ place: '/admin/legal-holds' }}
            />,
            '/admin/legal-holds',
        );
        const name = w(locale, 'accounts.admin.holds.place');
        await userEvent.click(page.getByRole('button', { name }).first());
        await userEvent.type(
            page.getByRole('textbox', {
                name: like(locale, 'accounts.admin.holds.id.person'),
            }),
            '01711000222',
        );
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'accounts.admin.holds.place.submit'),
            }),
        );

        expect(document.body.textContent).toContain(
            w(locale, 'accounts.admin.holds.error.person_shape'),
        );
        await check();
    });

    it('no doctor for the batch', async () => {
        await open(
            <Withdrawals {...withdrawals} />,
            '/admin/money/withdrawals',
        );
        for (const box of page.getByRole('checkbox').all()) {
            await userEvent.click(box);
        }

        expect(document.body.textContent).toContain(
            w(locale, 'money_office.withdrawals.choose_one'),
        );
        await check();
    });
});
