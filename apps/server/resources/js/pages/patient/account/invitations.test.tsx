// PA-89 Accept invitation (plan-WP-08 decisions 4, 14 and 38): the invitations to the viewer's own
// number. Until it is accepted a card shows only its kind, never who sent it or whom it is about.
// Accepting a family or caregiver invitation needs the 6-digit code told by voice; a family and an
// own-account invitation need the ticks of their texts, sent with the versions shown.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    AccountConsentText,
    InvitationsPageProps,
    ReceivedInvitationRow,
} from '@/types/accounts-pages';
import Invitations from './invitations';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const familyText: AccountConsentText = {
    key: 'family_membership',
    version: 2,
    locale: 'en',
    required: true,
    title: 'Joining a family',
    body: ['The other adults see your name.'],
    isDraft: false,
};

const requiredText: AccountConsentText = {
    key: 'signup_required',
    version: 4,
    locale: 'en',
    required: true,
    title: 'Terms and privacy',
    body: ['We keep your records safe.'],
    isDraft: false,
};

const optionalText: AccountConsentText = {
    key: 'signup_optional',
    version: 3,
    locale: 'en',
    required: false,
    title: 'Offers',
    body: ['We may send offers.'],
    isDraft: false,
};

const family: ReceivedInvitationRow = {
    invitationId: 'i1',
    kind: 'family_adult',
    expiresAt: '2026-12-27T04:00:00Z',
    acceptFrom: null,
    codeLength: 6,
    documents: [familyText],
    turnsOnTwoStep: false,
    acceptUrl: '/app/invitations/i1/accept',
    declineUrl: '/app/invitations/i1/decline',
};

const caregiver: ReceivedInvitationRow = {
    invitationId: 'i2',
    kind: 'caregiver',
    expiresAt: '2026-12-28T04:00:00Z',
    acceptFrom: null,
    codeLength: 6,
    documents: [],
    turnsOnTwoStep: true,
    acceptUrl: '/app/invitations/i2/accept',
    declineUrl: '/app/invitations/i2/decline',
};

const ownAccount: ReceivedInvitationRow = {
    invitationId: 'i3',
    kind: 'own_account',
    expiresAt: '2026-12-29T04:00:00Z',
    acceptFrom: null,
    codeLength: null,
    documents: [requiredText, optionalText],
    turnsOnTwoStep: false,
    acceptUrl: '/app/invitations/i3/accept',
    declineUrl: '/app/invitations/i3/decline',
};

const props: InvitationsPageProps = {
    stay: null,
    invitations: [family, caregiver, ownAccount],
    actions: { back: '/app/family' },
};

const familyCard = () =>
    screen.getByRole('region', { name: 'Invitation to join a family group' });
const caregiverCard = () =>
    screen.getByRole('region', { name: 'Invitation to care for someone' });
const ownAccountCard = () =>
    screen.getByRole('region', { name: 'Invitation to have your own account' });

/** The one real input behind the code boxes of a card (input-otp keeps a single input). */
function codeField(card: HTMLElement): HTMLInputElement {
    const field = card.querySelector('input[autocomplete="one-time-code"]');

    if (!field) {
        throw new Error('This card has no code field.');
    }

    return field as HTMLInputElement;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/invitations');
});

describe.each(looks)('invitations page, %s, %s', (locale, theme) => {
    it('has no axe violation with the three kinds', async () => {
        wear(theme);

        const { container } = renderKit(<Invitations {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Invitations for me' : 'আমার জন্য আমন্ত্রণ',
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation when empty', async () => {
        wear(theme);

        const { container } = renderKit(
            <Invitations {...props} invitations={[]} />,
            {
                locale,
            },
        );

        await expectNoAxeViolations(container);
    });

    it('has no axe violation in the decline dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        renderKit(<Invitations {...props} invitations={[family]} />, {
            locale,
        });

        await user.click(
            screen.getByRole('button', {
                name: locale === 'en' ? 'Decline' : 'প্রত্যাখ্যান করুন',
            }),
        );

        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('invitations page', () => {
    it('says so when no invitation is waiting', () => {
        renderKit(<Invitations {...props} invitations={[]} />);

        // The way back to the page that led here.
        expect(
            screen.getByRole('link', { name: 'Back to family' }),
        ).toHaveAttribute('href', '/app/family');

        expect(
            screen.getByText('No invitation is waiting for you'),
        ).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Accept' })).toBeNull();
    });

    it('shows each invitation by its kind only, with the day it ends', () => {
        renderKit(<Invitations {...props} />);

        expect(within(familyCard()).getByText(/27\/12\/2026/)).toBeVisible();
        expect(within(caregiverCard()).getByText(/28\/12\/2026/)).toBeVisible();
        expect(
            within(ownAccountCard()).getByText(/29\/12\/2026/),
        ).toBeVisible();
        expect(
            within(familyCard()).getByText(
                'You will see who invited you after you accept with the code.',
            ),
        ).toBeVisible();
    });

    it('asks for the 6-digit code where one was given by voice, not for an own account', () => {
        renderKit(<Invitations {...props} />);

        expect(codeField(familyCard())).toHaveAttribute('maxlength', '6');
        expect(codeField(caregiverCard())).toHaveAttribute('maxlength', '6');
        expect(
            ownAccountCard().querySelector(
                'input[autocomplete="one-time-code"]',
            ),
        ).toBeNull();
        expect(
            within(familyCard()).getByText(
                'The person who invited you tells you this code.',
            ),
        ).toBeVisible();
    });

    it('says that accepting a caregiver invitation turns on two-step sign-in', () => {
        renderKit(<Invitations {...props} />);

        expect(
            within(caregiverCard()).getByText(
                'Accepting turns on two-step sign-in for your account',
            ),
        ).toBeVisible();
        expect(
            within(familyCard()).queryByText(
                'Accepting turns on two-step sign-in for your account',
            ),
        ).toBeNull();
    });

    it('does not accept without the whole code', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.type(codeField(caregiverCard()), '4812');
        await user.click(
            within(caregiverCard()).getByRole('button', { name: 'Accept' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            within(caregiverCard()).getByText('Type the 6 digits of the code.'),
        ).toBeVisible();
    });

    it('does not accept without the required tick', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.type(codeField(familyCard()), '481205');
        await user.click(
            within(familyCard()).getByRole('button', { name: 'Accept' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            within(familyCard()).getByText('Tick the required box to go on.'),
        ).toBeVisible();
    });

    it('accepts a family invitation with the code, the tick and the version shown', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.type(codeField(familyCard()), '481205');
        await user.click(
            within(familyCard()).getByRole('checkbox', {
                name: /I agree \(required\)/,
            }),
        );
        await user.click(
            within(familyCard()).getByRole('button', { name: 'Accept' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/invitations/i1/accept');
        expect(post.mock.calls[0]?.[1]).toEqual({
            code: '481205',
            ticks: { family_membership: true },
            versions: { family_membership: 2 },
            shownLocale: 'en',
        });
    });

    it('accepts a caregiver invitation with the code and no ticks', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.type(codeField(caregiverCard()), '930117');
        await user.click(
            within(caregiverCard()).getByRole('button', { name: 'Accept' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe('/app/invitations/i2/accept');
        expect(post.mock.calls[0]?.[1]).toEqual({
            code: '930117',
            ticks: {},
            versions: {},
        });
    });

    it('accepts an own-account invitation with the two ticks and no code', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.click(
            within(ownAccountCard()).getByRole('checkbox', {
                name: /I agree \(required\)/,
            }),
        );
        await user.click(
            within(ownAccountCard()).getByRole('button', { name: 'Accept' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe('/app/invitations/i3/accept');
        expect(post.mock.calls[0]?.[1]).toEqual({
            code: null,
            ticks: { signup_required: true, signup_optional: false },
            versions: { signup_required: 4, signup_optional: 3 },
            shownLocale: 'en',
        });
    });

    it('shows the accept as busy and sends it once', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.type(codeField(caregiverCard()), '930117');

        // Kept from before the press.
        const accept = within(caregiverCard()).getByRole('button', {
            name: 'Accept',
        });

        await user.click(accept);
        expect(accept).toHaveAttribute('aria-busy', 'true');
        await user.click(accept);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('shows a wrong code from the server on the card that was sent, and empties the boxes', async () => {
        const user = userEvent.setup();
        const view = renderKit(<Invitations {...props} />);

        await user.type(codeField(caregiverCard()), '930117');
        await user.click(
            within(caregiverCard()).getByRole('button', {
                name: 'Accept',
            }),
        );

        // The server answers with the page again and the refusal in Inertia's errors.
        signedIn(
            {
                errors: {
                    code: 'This code is not right. You have 4 tries left.',
                },
            },
            '/app/invitations',
        );

        const callbacks = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            callbacks.onError?.({
                code: 'This code is not right. You have 4 tries left.',
            });
            callbacks.onFinish?.();
        });
        view.rerender(<Invitations {...props} />);

        expect(
            within(caregiverCard()).getByText(
                'This code is not right. You have 4 tries left.',
            ),
        ).toBeVisible();
        expect(
            within(familyCard()).queryByText(
                'This code is not right. You have 4 tries left.',
            ),
        ).toBeNull();
        expect(codeField(caregiverCard())).toHaveValue('');
    });

    it('declines only after a confirm that says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...props} />);

        await user.click(
            within(familyCard()).getByRole('button', { name: 'Decline' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Decline this invitation?',
        });

        expect(dialog).toHaveTextContent(
            'The person who invited you is told that you declined.',
        );
        expect(dialog).toHaveTextContent(
            'Nothing is shared and nothing changes in your account.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Decline' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/invitations/i1/decline');
    });

    it('shows a refusal of the whole action', () => {
        signedIn(
            {
                errors: {
                    form: 'This invitation is no longer open. Ask for a new one.',
                },
            },
            '/app/invitations',
        );
        renderKit(<Invitations {...props} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This invitation is no longer open. Ask for a new one.',
        );
    });
});
