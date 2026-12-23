// AD-09 patient account look-up (plan-WP-08 decision 36): the phone and the reason go only in the
// body of a POST and both fields are empty again after a search; a miss has one wording; the result
// is read-only (masked phone, family composition); lock, unlock and sign-out say what happens and
// take a reason; a number move is never started here. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    AccountLookupPageProps,
    LookedUpAccount,
} from '@/types/admin-pages';
import AccountLookup from './lookup';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const account: LookedUpAccount = {
    userId: 'u1',
    personId: 'p1',
    name: 'Amina Begum',
    phoneMasked: '*******678',
    kind: 'patient',
    status: 'active',
    createdAt: '2026-11-02T09:00:00+06:00',
    lastSignInAt: '2026-12-20T18:30:00+06:00',
    deviceCount: 2,
    openDataRequests: 1,
    families: [
        {
            groupId: 'g1',
            name: "Amina's family",
            members: [
                {
                    personId: 'p1',
                    name: 'Amina Begum',
                    role: 'holder',
                    relationship: null,
                    joinedAt: '2026-11-02T09:00:00+06:00',
                },
                {
                    personId: 'p2',
                    name: 'Rafi',
                    role: 'dependant',
                    relationship: 'son',
                    joinedAt: '2026-11-05T09:00:00+06:00',
                },
            ],
        },
    ],
    removedDependants: [],
    leftNumberAt: null,
    leftNumberBy: null,
    lock: null,
    actions: {
        lock: '/admin/accounts/lookups/l1/lock',
        unlock: null,
        lockForReturn: null,
        signOutAll: '/admin/accounts/lookups/l1/sign-out',
        history: '/admin/accounts/lookups/l1/history',
    },
};

const empty: AccountLookupPageProps = {
    searched: false,
    account: null,
    actions: {
        search: '/admin/accounts/search',
        phoneMoves: '/admin/phone-moves',
    },
};

const found: AccountLookupPageProps = { ...empty, searched: true, account };

async function typeSearch(
    user: ReturnType<typeof userEvent.setup>,
    phone: string,
    reason: string,
) {
    await user.type(
        screen.getByRole('textbox', { name: /^Phone number/ }),
        phone,
    );

    if (reason !== '') {
        await user.type(
            screen.getByRole('textbox', { name: /^Reason for opening/ }),
            reason,
        );
    }

    await user.click(screen.getByRole('button', { name: 'Find account' }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/accounts', {
        permissions: ['accounts.patient_lookup'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'patient account look-up, %s',
    (_name, look) => {
        it('has the title, the logged note, the result and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<AccountLookup {...found} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Patient accounts' : 'রোগীর অ্যাকাউন্ট',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText(
                    en ? 'You are being logged' : 'আপনার কাজ লগ হচ্ছে',
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('heading', { level: 2, name: 'Amina Begum' }),
            ).toBeInTheDocument();
            expect(screen.getByText('*******678')).toBeInTheDocument();
            expect(
                screen.getByText(en ? 'Dependant' : 'নির্ভরশীল সদস্য'),
            ).toBeInTheDocument();
            expect(screen.getByText(en ? 'Son' : 'ছেলে')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('a miss has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <AccountLookup {...empty} searched />,
                { locale: look.locale },
            );

            expect(
                screen.getByText(
                    look.locale === 'en'
                        ? 'No account for this number'
                        : 'এই নম্বরে কোনো অ্যাকাউন্ট নেই',
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('patient account look-up', () => {
    it('sends the phone and the reason only in the body of a POST', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(
            user,
            '01712345678',
            'The patient called about a sign-in problem',
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/admin/accounts/search',
            {
                phone: '+8801712345678',
                reason: 'The patient called about a sign-in problem',
            },
            expect.any(Object),
        );
        // Never a GET and never a visit whose address could carry the number.
        expect(get).not.toHaveBeenCalled();
        expect(visit).not.toHaveBeenCalled();
    });

    it('both fields are empty again after a search', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(
            user,
            '01712345678',
            'The patient called about a sign-in problem',
        );
        const sent = post.mock.calls[0][2] as {
            onSuccess: (page: unknown) => void;
        };
        act(() => sent.onSuccess({ props: {} }));

        expect(
            screen.getByRole('textbox', { name: /^Phone number/ }),
        ).toHaveValue('');
        expect(
            screen.getByRole('textbox', { name: /^Reason for opening/ }),
        ).toHaveValue('');
    });

    it('a reason under 10 characters is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(user, '01712345678', 'too short');

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('Write a reason of at least 10 characters.'),
        ).toBeInTheDocument();
    });

    it('a search without a reason is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(user, '01712345678', '');

        expect(post).not.toHaveBeenCalled();
    });

    it('half a phone number is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(
            user,
            '01712',
            'The patient called about a sign-in problem',
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('Type the full mobile number.'),
        ).toBeInTheDocument();
    });

    it('shows what the server says about a field', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...empty} />);

        await typeSearch(
            user,
            '01712345678',
            'The patient called about a sign-in problem',
        );
        const sent = post.mock.calls[0][2] as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ reason: 'Write the reason again.' }));

        expect(screen.getByText('Write the reason again.')).toBeInTheDocument();
    });

    it('before a search there is no result and no miss', () => {
        renderKit(<AccountLookup {...empty} />);

        expect(screen.queryByText('No account for this number')).toBeNull();
        expect(screen.getByText('No search yet')).toBeInTheDocument();
    });

    it('a miss says the one sentence and shows no account', () => {
        renderKit(<AccountLookup {...empty} searched />);

        expect(
            screen.getByText('No account for this number'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Lock account' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Sign out all devices' }),
        ).toBeNull();
    });

    it('shows the minimum of the account and the family, read-only', () => {
        renderKit(<AccountLookup {...found} />);

        expect(screen.getByText('Active')).toBeInTheDocument();
        expect(screen.getByText('02/11/2026')).toBeInTheDocument();
        expect(screen.getByText("Amina's family")).toBeInTheDocument();
        expect(screen.getByText('Holder')).toBeInTheDocument();
        expect(screen.getByText('Rafi')).toBeInTheDocument();
        expect(
            screen.getByText(
                'Read only. Staff cannot change a family: guide the patient, who makes the change.',
            ),
        ).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'History' })).toHaveAttribute(
            'href',
            '/admin/accounts/lookups/l1/history',
        );
    });

    it('an account in no group says so', () => {
        renderKit(
            <AccountLookup {...found} account={{ ...account, families: [] }} />,
        );

        expect(
            screen.getByText('This account is in no family group.'),
        ).toBeInTheDocument();
    });

    it('locks with a reason, after saying what happens and to whom', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...found} />);

        await user.click(screen.getByRole('button', { name: 'Lock account' }));
        const dialog = screen.getByRole('alertdialog');

        expect(
            within(dialog).getByText('Lock the account of Amina Begum?'),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByText(
                'This patient is signed out at once and cannot sign in until the account is unlocked.',
            ),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByRole('button', { name: 'Lock account' }),
        ).toBeDisabled();

        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Reported stolen phone',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Lock account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/accounts/lookups/l1/lock',
            { reason: 'Reported stolen phone' },
            expect.any(Object),
        );
    });

    it('signs out every device with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<AccountLookup {...found} />);

        await user.click(
            screen.getByRole('button', { name: 'Sign out all devices' }),
        );
        const dialog = screen.getByRole('alertdialog');

        expect(
            within(dialog).getByText('Sign Amina Begum out on every device?'),
        ).toBeInTheDocument();

        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Asked by the patient',
        );
        await user.click(
            within(dialog).getByRole('button', {
                name: 'Sign out all devices',
            }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/accounts/lookups/l1/sign-out',
            { reason: 'Asked by the patient' },
            expect.any(Object),
        );
    });

    it('offers unlock only for a locked account with the key', async () => {
        const user = userEvent.setup();
        renderKit(
            <AccountLookup
                {...found}
                account={{
                    ...account,
                    status: 'locked',
                    actions: {
                        ...account.actions,
                        lock: null,
                        unlock: '/admin/accounts/lookups/l1/unlock',
                    },
                }}
            />,
        );

        expect(screen.getByText('Locked')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Lock account' }),
        ).toBeNull();

        await user.click(
            screen.getByRole('button', { name: 'Unlock account' }),
        );
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Identity confirmed',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Unlock account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/accounts/lookups/l1/unlock',
            { reason: 'Identity confirmed' },
            expect.any(Object),
        );
    });

    it('no unlock button without the unlock address', () => {
        renderKit(<AccountLookup {...found} />);

        expect(
            screen.queryByRole('button', { name: 'Unlock account' }),
        ).toBeNull();
    });

    it('only links to the number move queue, and only with the key', () => {
        const { unmount } = renderKit(<AccountLookup {...found} />);

        expect(
            screen.getByRole('link', { name: 'Number move requests' }),
        ).toHaveAttribute('href', '/admin/phone-moves');
        expect(
            screen.queryByRole('button', { name: /number.move/i }),
        ).toBeNull();
        unmount();

        renderKit(
            <AccountLookup
                {...found}
                actions={{ ...found.actions, phoneMoves: null }}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'Number move requests' }),
        ).toBeNull();
    });
});
