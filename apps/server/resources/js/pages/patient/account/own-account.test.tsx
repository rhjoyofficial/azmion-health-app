// PA-92 Move to own account (plan-WP-08 decision 38, FL-41): a dependant who reached the
// own-account age can get their own login. A managing adult types the young person's number,
// confirms it once and starts the move (step-up and cool-off, decision 46); one move can wait at a
// time and any managing adult may cancel it. "Keep as is for now" changes nothing.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    looks,
    signedIn,
    stepUp,
    useLooks,
    wear,
} from '@/kit/accounts/test-support';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { OwnAccountPageProps } from '@/types/accounts-pages';
import OwnAccount from './own-account';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onFinish?: () => void;
};

function pageWith(problem: { code: string } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

const props: OwnAccountPageProps = {
    person: { personId: 'p4', name: 'Farid Ahmed' },
    ownAccountAge: 18,
    pending: null,
    stepUp,
    problem: null,
    actions: {
        start: '/app/people/p4/own-account',
        back: '/app/people/p4',
    },
};

const waiting: OwnAccountPageProps = {
    ...props,
    pending: {
        invitationId: 'i7',
        phoneMasked: '********432',
        startedBy: 'Karim Uddin',
        startedAt: '2026-12-20T04:00:00Z',
        expiresAt: '2026-12-27T04:00:00Z',
        cancelUrl: '/app/people/p4/own-account/i7',
    },
    actions: { ...props.actions, start: null },
};

/** Types the number and presses Continue: the confirm dialog opens. */
async function typeNumber(user: ReturnType<typeof userEvent.setup>) {
    await user.type(
        screen.getByRole('textbox', { name: /Their own mobile number/ }),
        '01812345678',
    );
    await user.click(screen.getByRole('button', { name: 'Continue' }));
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p4/own-account');
});

describe.each(looks)('move to own account, %s, %s', (locale, theme) => {
    it('has no axe violation on the form', async () => {
        wear(theme);

        const { container } = renderKit(<OwnAccount {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Move to own account' : 'নিজের অ্যাকাউন্টে সরান',
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation while a move waits', async () => {
        wear(theme);

        const { container } = renderKit(<OwnAccount {...waiting} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation in the cancel dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        renderKit(<OwnAccount {...waiting} />, { locale });

        await user.click(
            screen.getByRole('button', {
                name: locale === 'en' ? 'Cancel the move' : 'সরানো বাতিল করুন',
            }),
        );

        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('move to own account', () => {
    it('says who can now have an own account and what the move does', () => {
        renderKit(<OwnAccount {...props} />);

        expect(
            screen.getByText('Farid Ahmed can now have an own account'),
        ).toBeVisible();
        expect(
            screen.getByText(
                'From age 18 a person can sign in with their own number and look after their own health record.',
            ),
        ).toBeVisible();
        expect(
            screen.getByText(
                'After Farid Ahmed accepts, the record moves to their account and you no longer manage it.',
            ),
        ).toBeVisible();
    });

    it('"Keep as is for now" goes back and sends nothing', () => {
        renderKit(<OwnAccount {...props} />);

        expect(
            screen.getByRole('link', { name: 'Keep as is for now' }),
        ).toHaveAttribute('href', '/app/people/p4');
        expect(screen.getByText('We ask again in 30 days.')).toBeVisible();
        expect(post).not.toHaveBeenCalled();
    });

    it('asks for a number before anything else', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...props} />);

        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /Their own mobile number/ }),
        ).toHaveAttribute('aria-invalid', 'true');
        expect(post).not.toHaveBeenCalled();
    });

    it('confirms the number once, as typed, and says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...props} />);

        await typeNumber(user);

        const dialog = screen.getByRole('alertdialog', {
            name: 'Is this the right number? +880 1812-345678',
        });

        expect(dialog).toHaveTextContent(
            'We send a text message to this number. It says an invitation is waiting, nothing more.',
        );
        expect(dialog).toHaveTextContent(
            'When Farid Ahmed signs in with this number and accepts, the health record moves to that account.',
        );
        expect(post).not.toHaveBeenCalled();
    });

    it('starts the move only after the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Start the move',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p4/own-account');
        expect(post.mock.calls[0]?.[1]).toEqual({
            phone: '+8801812345678',
            confirmed: true,
        });
    });

    it('shows the start as busy and sends it once', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...props} />);

        await typeNumber(user);

        // Kept from before the press: a busy button is named "Loading Start the move".
        const start = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Start the move' },
        );

        await user.click(start);
        expect(start).toHaveAttribute('aria-busy', 'true');
        await user.click(start);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('asks for the second step when the server wants it, then sends the same again', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Start the move',
            }),
        );

        const first = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            first.onSuccess?.(pageWith({ code: 'step_up_required' }));
            first.onFinish?.();
        });

        const stepUpDialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });

        await user.type(
            stepUpDialog.querySelector('input') as HTMLInputElement,
            '482913',
        );
        expect(post.mock.calls[1]?.[0]).toBe('/app/step-up');

        const second = post.mock.calls[1]?.[2] as Callbacks;

        act(() => {
            second.onSuccess?.(pageWith(null));
            second.onFinish?.();
        });

        expect(post.mock.calls[2]?.[0]).toBe('/app/people/p4/own-account');
        expect(post.mock.calls[2]?.[1]).toEqual({
            phone: '+8801812345678',
            confirmed: true,
        });
    });

    it('shows the refusal of the number from the server on the field', () => {
        signedIn(
            {
                errors: {
                    phone: "This is your own number. Enter the other person's number.",
                },
            },
            '/app/people/p4/own-account',
        );
        renderKit(<OwnAccount {...props} />);

        const field = screen.getByRole('textbox', {
            name: /Their own mobile number/,
        });

        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(field).toHaveAccessibleDescription(
            /This is your own number\. Enter the other person's number\./,
        );
    });

    it('shows a refusal of the whole action and the cool-off', () => {
        signedIn(
            { errors: { form: 'This invitation is no longer open.' } },
            '/app/people/p4/own-account',
        );
        renderKit(
            <OwnAccount
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain('This invitation is no longer open.');
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });

    it('while a move waits: shows who started it and the masked number, and no form', () => {
        renderKit(<OwnAccount {...waiting} />);

        const card = screen.getByRole('region', { name: 'A move is waiting' });

        expect(within(card).getByText('********432')).toBeVisible();
        expect(within(card).getByText('Karim Uddin')).toBeVisible();
        expect(within(card).getByText(/20\/12\/2026/)).toBeVisible();
        expect(within(card).getByText(/27\/12\/2026/)).toBeVisible();
        expect(
            screen.queryByRole('textbox', { name: /Their own mobile number/ }),
        ).toBeNull();
        expect(screen.queryByRole('button', { name: 'Continue' })).toBeNull();
    });

    it('cancels a waiting move only after a confirm that says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...waiting} />);

        await user.click(
            screen.getByRole('button', { name: 'Cancel the move' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Cancel the move of Farid Ahmed?',
        });

        expect(dialog).toHaveTextContent(
            'The invitation stops working and the record stays in the family group.',
        );
        expect(dialog).toHaveTextContent('You can start a new move later.');
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Cancel the move' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p4/own-account/i7');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });
});
