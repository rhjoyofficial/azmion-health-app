// What staff type as a reason stays as typed, also after the person is erased (plan-WP-08 decision 33,
// the last note of its table): so every such form says "write no name here", in both languages.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    consentLog,
    fillCheck,
    foundAccount,
    holdsPage,
    lookupPage,
    pendingMove,
    verifiedMove,
} from '@/kit/test/accounts-admin';
import { pageOf, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { LookedUpAccount } from '@/types/admin-pages';
import AccountLookup from './accounts/lookup';
import PhoneMove from './accounts/phone-move';
import ConsentLog from './consent-log';
import DataRequests from './data-rights/index';
import LegalHolds from './legal-holds';

const LOCALES = ['en', 'bn'] as const;
type Locale = (typeof LOCALES)[number];

const NO_NAME: Record<Locale, RegExp> = {
    en: /Write no name here/,
    bn: /এখানে কোনো নাম/,
};

const LOOKUP = '/admin/accounts/lookups/l1';

const account: LookedUpAccount = {
    ...foundAccount,
    leftNumberAt: '2026-12-17T10:00:00+06:00',
    leftNumberBy: 'support',
    actions: {
        ...foundAccount.actions,
        lock: '/admin/accounts/u1/lock',
        unlock: '/admin/accounts/u1/unlock',
        signOutAll: '/admin/accounts/u1/sign-out-all',
        lockForReturn: `${LOOKUP}/lock-for-return`,
    },
};

const press = async (locale: Locale, key: string) =>
    userEvent
        .setup()
        .click(screen.getByRole('button', { name: w(locale, key) }));
const boxes = () => screen.getAllByRole('textbox');
const last = () => boxes()[boxes().length - 1];

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/accounts', {
        permissions: ['accounts.patient_lookup'],
    });
});

describe.each(LOCALES)('a reason that is kept as typed, %s', (locale) => {
    it('the search of a patient account', () => {
        renderKit(<AccountLookup {...lookupPage} />, { locale });

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it.each([
        'accounts.admin.lookup.lock',
        'accounts.admin.lookup.unlock',
        'accounts.admin.lookup.sign_out',
        'accounts.admin.lookup.return',
    ])('a change on the account found: %s', async (key) => {
        renderKit(<AccountLookup {...lookupPage} account={account} />, {
            locale,
        });
        await press(locale, key);

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it('the search of the consent log', () => {
        renderKit(<ConsentLog {...consentLog} />, { locale });

        // The dates stand after the reason here.
        expect(
            screen.getByRole('textbox', {
                name: new RegExp(
                    w(locale, 'accounts.admin.reason_for_opening'),
                ),
            }),
        ).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it('a request opened for a removed dependant', async () => {
        renderKit(
            <DataRequests
                requests={pageOf([])}
                filters={{
                    status: null,
                    type: null,
                    overdue: false,
                    mine: false,
                }}
                actions={{ openForRemoved: '/admin/data-requests' }}
            />,
            { locale },
        );
        await press(locale, 'accounts.admin.requests.open');

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it('a legal hold, placed', async () => {
        renderKit(<LegalHolds {...holdsPage} />, { locale });
        await press(locale, 'accounts.admin.holds.place');

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it('the check note of a number move', () => {
        renderKit(<PhoneMove {...pendingMove} />, { locale });

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });

    it.each([
        'accounts.admin.move.approve.confirm',
        'accounts.admin.move.refuse.confirm',
    ])('the decision on a number move: %s', async (key) => {
        renderKit(<PhoneMove {...verifiedMove} />, { locale });
        await press(locale, key);

        expect(last()).toHaveAccessibleDescription(NO_NAME[locale]);
    });
});

describe('a reason that is kept as typed, the dialogs behind a form', () => {
    it('the check of a number move', async () => {
        const user = userEvent.setup();
        renderKit(<PhoneMove {...pendingMove} />);
        await fillCheck(
            user,
            'Nobody answered',
            'Video call done, the face matches',
        );
        await user.click(
            screen.getByRole('button', { name: 'Mark as checked' }),
        );

        expect(last()).toHaveAccessibleDescription(NO_NAME.en);
    });

    it('a legal hold, released', async () => {
        const user = userEvent.setup();
        renderKit(<LegalHolds {...holdsPage} />);
        await user.click(
            screen.getAllByRole('button', { name: /Release the hold/ })[0],
        );

        expect(last()).toHaveAccessibleDescription(NO_NAME.en);
    });
});
