// The words of the accounts pages of staff (plan-WP-08, second round): a person is "ব্যক্তি" on every
// staff page, and each refusal of a number move has words of its own that reach the page as they
// are. A code that falls back to a general sentence would leave staff without a next step.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    confirmWithReason,
    refuse,
    verifiedMove,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import PhoneMove from './phone-move';

type Words = Record<string, string>;

const read = (namespace: string, locale: 'bn' | 'en') =>
    JSON.parse(
        readFileSync(
            join(process.cwd(), 'lang/json', namespace, `${locale}.json`),
            'utf8',
        ),
    ) as Words;

/** Every 403, 409 and 503 of the number move, and the full list of hidden items. */
const codes = [
    'phone_move_account_changed',
    'phone_move_changed',
    'phone_move_check_again',
    'phone_move_closed',
    'phone_move_expired',
    'phone_move_family_without_holder',
    'phone_move_first_checker',
    'phone_move_needs_admin',
    'phone_move_needs_unlock',
    'phone_move_not_warned',
    'phone_move_own_number',
    'phone_move_owner_does_not_know',
    'phone_move_same_person',
    'phone_move_text_not_sent',
    'phone_move_too_early',
    'phone_move_unavailable',
    'hidden_list_full',
];

/** The refusals only staff read. */
const staffErrors = [
    'correction_needs_declaration',
    'hold_subject_erased',
    'outcome_required',
    'requester_locked',
    'requester_without_right',
];

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/phone-moves/m1', {
        permissions: ['accounts.phone_move.approve'],
    });
});

describe('a person in Bangla', () => {
    it('is "ব্যক্তি" on every accounts page of staff', () => {
        const pages = Object.entries(read('accounts', 'bn')).filter(([key]) =>
            key.startsWith('accounts.admin.'),
        );
        const errors = read('accounts_errors', 'bn');

        expect(pages.length).toBeGreaterThan(200);
        expect(
            pages
                .filter(([, words]) => words.includes('মানুষ'))
                .map(([key]) => key),
        ).toEqual([]);
        expect(
            staffErrors.filter((code) =>
                errors[`accounts_errors.${code}`]?.includes('মানুষ'),
            ),
        ).toEqual([]);
    });
});

describe('a refusal of a number move', () => {
    it.each(['en', 'bn'] as const)('has words of its own, %s', (locale) => {
        const errors = read('accounts_errors', locale);
        const words = codes.map((code) => errors[`accounts_errors.${code}`]);

        expect(words.filter((line) => !line)).toEqual([]);
        expect(new Set(words).size).toBe(codes.length);
        // No other code shares its words with one of these.
        expect(
            Object.values(errors).filter((line) => words.includes(line)),
        ).toHaveLength(codes.length);
    });

    it.each(codes.filter((code) => code.startsWith('phone_move_')))(
        'reaches the page as the server said it: %s',
        async (code) => {
            const words = read('accounts_errors', 'en')[
                `accounts_errors.${code}`
            ];
            const user = userEvent.setup();
            renderKit(<PhoneMove {...verifiedMove} />);

            await user.click(
                screen.getByRole('button', { name: 'Approve the move' }),
            );
            await confirmWithReason(user, 'Approve the move', 'Agreed');
            refuse('post', { form: words });

            expect(screen.getByRole('alert')).toHaveTextContent(words);
        },
    );
});
