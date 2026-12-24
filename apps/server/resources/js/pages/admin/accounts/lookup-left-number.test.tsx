// AD-09 when the search was for a number the account LEFT (plan-WP-08 decision 37): the caller may be
// the owner after a theft, or somebody with the owner's old phone. The page says so, says what the
// lock of the account is, what an unlock would mean, and who may take the next step.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    STEP_UP,
    confirmWithReason,
    foundAccount,
    lastWrite,
    lookupPage,
} from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { LookedUpAccount } from '@/types/admin-pages';
import AccountLookup from './lookup';

const LOOKUP = '/admin/accounts/lookups/l1';

const left: LookedUpAccount = {
    ...foundAccount,
    leftNumberAt: '2026-12-17T10:00:00+06:00',
    leftNumberBy: 'support',
    actions: {
        ...foundAccount.actions,
        lockForReturn: `${LOOKUP}/lock-for-return`,
    },
};

const lockedForIt: LookedUpAccount = {
    ...left,
    status: 'locked',
    lock: {
        for: 'left_number',
        by: 'link',
        at: '2026-12-19T10:00:00+06:00',
    },
    actions: {
        ...left.actions,
        lock: null,
        unlock: `${LOOKUP}/unlock`,
        lockForReturn: null,
    },
};

const show = (account: LookedUpAccount, locale: 'bn' | 'en' = 'en') =>
    renderKit(<AccountLookup {...lookupPage} account={account} />, { locale });

const button = (name: string) => screen.getByRole('button', { name });
const noButton = (name: string) =>
    expect(screen.queryByRole('button', { name })).toBeNull();

const MEANING =
    "Unlocking says that the number the account has now is the owner's. It ends the way back for the number it left, and the next sign-in needs a new PIN.";

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/accounts', {
        permissions: ['accounts.patient_lookup'],
        stepUp: STEP_UP,
    });
});

describe('a search for a number the account left', () => {
    it.each([
        [
            'support',
            'It left that number on 17/12/2026 10:00 am, by support. Two staff members decided it.',
        ],
        [
            'both_codes',
            'It left that number on 17/12/2026 10:00 am, with a code to both numbers.',
        ],
        [null, 'It left that number on 17/12/2026 10:00 am.'],
    ] as const)('says when and how, %s', (leftNumberBy, words) => {
        show({ ...left, leftNumberBy });

        expect(
            screen.getByText('This account left the number you searched'),
        ).toBeInTheDocument();
        expect(screen.getByText(words)).toBeInTheDocument();
        expect(
            screen.getByText(/^The phone below is the number it has now\./),
        ).toBeInTheDocument();
    });

    it('an admin can lock it for the holder of that number', async () => {
        const user = userEvent.setup();
        show(left);

        await user.click(button('Lock for the number it left'));
        const dialog = within(screen.getByRole('alertdialog'));

        expect(
            dialog.getByText(
                'Lock the account of Amina Begum for the number it left?',
            ),
        ).toBeInTheDocument();
        expect(
            dialog.getByText(/^Every device is signed out at once/),
        ).toBeInTheDocument();
        await confirmWithReason(user, 'Lock for the number it left');

        expect(lastWrite('post').data).toEqual({
            reason: 'A written reason of enough length',
        });
    });

    it('who may not lock it is told to ask an admin now', () => {
        show({ ...left, actions: { ...left.actions, lockForReturn: null } });

        noButton('Lock for the number it left');
        expect(
            screen.getByText(/Ask an admin to search this number now\./),
        ).toBeInTheDocument();
    });

    it('a closed account asks nobody to lock it', () => {
        show({
            ...left,
            status: 'closed',
            actions: { ...left.actions, lock: null, lockForReturn: null },
        });

        expect(screen.queryByText(/Ask an admin to search/)).toBeNull();
    });

    it('a search for the number of now says nothing about it', () => {
        show(foundAccount);

        expect(screen.queryByText(/left the number you searched/)).toBeNull();
        noButton('Lock for the number it left');
    });
});

describe('an account locked for the number it left', () => {
    it.each([
        [
            'link',
            'The holder of the number it left locked it with the link in the text, on 19/12/2026 10:00 am.',
        ],
        [
            'admin',
            'An admin locked it for the holder of the number it left, on 19/12/2026 10:00 am.',
        ],
    ] as const)('says who locked it: %s', (by, words) => {
        show({ ...lockedForIt, lock: { ...lockedForIt.lock!, by } });

        expect(
            screen.getByText('Locked for the number it left'),
        ).toBeInTheDocument();
        expect(screen.getByText(words)).toBeInTheDocument();
        expect(screen.getByText(MEANING)).toBeInTheDocument();
    });

    it('leaves out who when the event is no longer kept', () => {
        show({
            ...lockedForIt,
            lock: { for: 'left_number', by: null, at: null },
        });

        expect(screen.getByText(MEANING)).toBeInTheDocument();
        expect(screen.queryByText(/null|Invalid/)).toBeNull();
    });

    it('also when the search was for the number it has now', () => {
        show({ ...lockedForIt, leftNumberAt: null, leftNumberBy: null });

        expect(screen.getByText(MEANING)).toBeInTheDocument();
    });

    it('the unlock dialog says what the unlock means, not that the old PIN works', async () => {
        const user = userEvent.setup();
        show(lockedForIt);

        await user.click(button('Unlock account'));
        const dialog = within(screen.getByRole('alertdialog'));

        expect(
            dialog.getByText(
                /The holder of the number it left can no longer ask for it back\. The next sign-in needs a new PIN\./,
            ),
        ).toBeInTheDocument();
        expect(
            dialog.queryByText(/can sign in again with their PIN/),
        ).toBeNull();
    });

    it('a lock of staff keeps its own words', async () => {
        const user = userEvent.setup();
        show({
            ...lockedForIt,
            leftNumberAt: null,
            leftNumberBy: null,
            lock: { for: 'staff', by: null, at: null },
        });

        expect(screen.queryByText(MEANING)).toBeNull();
        await user.click(button('Unlock account'));
        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'This patient can sign in again with their PIN.',
            ),
        ).toBeInTheDocument();
    });

    it('who may not unlock is told who can', () => {
        show({
            ...lockedForIt,
            actions: { ...lockedForIt.actions, unlock: null },
        });

        noButton('Unlock account');
        expect(
            screen.getByText(
                'Only somebody who may unlock accounts can open this one. Ask an admin.',
            ),
        ).toBeInTheDocument();
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'a number the account left, %s',
    (_name, look) => {
        it.each([
            ['open', left],
            ['locked', lockedForIt],
        ])('has no axe violation, %s', async (_state, account) => {
            applyTheme(look.theme);
            const { container } = show(account, look.locale);

            await expectNoAxeViolations(container);
        });
    },
);
