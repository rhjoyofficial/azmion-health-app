// PA-88 Invite a family adult (plan-WP-08 decision 14): the number is typed, confirmed once as it
// was typed, and only then sent (step-up and cool-off, decision 46). The page the send comes back
// to shows the 6-digit code once, to pass on by voice; the waiting list shows masked numbers only.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, stepUp, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { InviteAdultPageProps } from '@/types/accounts-pages';
import InviteAdult from './invite-adult';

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

const props: InviteAdultPageProps = {
    grownDependants: [],
    group: { groupId: 'g1', name: "Rahima's family" },
    pending: [
        {
            invitationId: 'i1',
            phoneMasked: '********678',
            relationship: 'sibling',
            sentAt: '2026-12-20T04:00:00Z',
            expiresAt: '2026-12-27T04:00:00Z',
            cancelUrl: '/app/family/invitations/i1',
        },
    ],
    issuedCode: null,
    stepUp,
    problem: null,
    actions: {
        submit: '/app/family/g1/invitations',
        back: '/app/family',
    },
};

/** Every key and value a browser store holds, as one text. */
function stored(store: Storage): string {
    return Object.keys(store)
        .map((key) => `${key} ${store.getItem(key) ?? ''}`)
        .join(' ');
}

/** Types the number and presses Continue: the confirm dialog opens. */
const relation = () =>
    screen.getByRole('combobox', { name: /Who they are to you/ });

async function typeNumber(user: ReturnType<typeof userEvent.setup>) {
    await user.type(
        screen.getByRole('textbox', { name: /Their mobile number/ }),
        '01712345678',
    );
    await user.selectOptions(relation(), 'sibling');
    await user.click(screen.getByRole('button', { name: 'Continue' }));
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/family/invite');
});

describe.each(looks)('invite a family adult, %s, %s', (locale, theme) => {
    it('has no axe violation, with a waiting invitation and a code', async () => {
        wear(theme);

        const { container } = renderKit(
            <InviteAdult {...props} issuedCode="481205" />,
            { locale },
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en'
                ? 'Invite a family adult'
                : 'পরিবারের একজন প্রাপ্তবয়স্ককে আমন্ত্রণ জানান',
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation with a field error', async () => {
        wear(theme);
        signedIn(
            { errors: { phone: 'This is your own number.' } },
            '/app/family/invite',
        );

        const { container } = renderKit(<InviteAdult {...props} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });
});

describe('invite a family adult', () => {
    it('names the grown-up dependants, and goes on only when they agreed', async () => {
        const user = userEvent.setup();
        renderKit(
            <InviteAdult
                {...props}
                grownDependants={[{ id: 'm7', name: 'Abdul Karim' }]}
            />,
        );

        expect(
            screen.getByText(/these grown-up dependants: Abdul Karim/),
        ).toBeVisible();
        await typeNumber(user);
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(screen.getByText(/Ask them first, and tick this/)).toBeVisible();

        await user.click(
            screen.getByRole('checkbox', {
                name: /They have agreed to this: Abdul Karim/,
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));
        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            agreed: true,
            dependants: ['m7'],
        });
    });

    it('asks nothing when no dependant is grown up', () => {
        renderKit(<InviteAdult {...props} />);

        expect(screen.queryByRole('checkbox')).toBeNull();
    });

    it('goes back to the family page and names the group', () => {
        renderKit(<InviteAdult {...props} />);

        expect(
            screen.getByRole('link', { name: 'Back to family' }),
        ).toHaveAttribute('href', '/app/family');
        expect(screen.getByText("They join Rahima's family.")).toBeVisible();

        // Said before the button that goes on, not after the invitation went out.
        const what = screen.getByText(
            'An adult who joins can see and manage everything about the children and other dependants of the family, also items that were hidden from them before.',
        );

        expect(what).toBeVisible();
        expect(
            what.compareDocumentPosition(
                screen.getByRole('button', { name: 'Continue' }),
            ) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).not.toBe(0);
    });

    it('says the group is made with the first invitation when there is none', () => {
        renderKit(<InviteAdult {...props} group={null} pending={[]} />);

        expect(
            screen.getByText(
                'Your family group is made when you send the first invitation.',
            ),
        ).toBeVisible();
        expect(screen.getByText('No invitation is waiting.')).toBeVisible();
    });

    it('asks for a number before anything else', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /Their mobile number/ }),
        ).toHaveAttribute('aria-invalid', 'true');
        expect(post).not.toHaveBeenCalled();
    });

    it('confirms the number once, as typed, and says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);

        const dialog = screen.getByRole('alertdialog', {
            name: 'Is this the right number? +880 1712-345678',
        });

        expect(dialog).toHaveTextContent(
            'We send a text message to this number. It says an invitation is waiting, nothing more.',
        );
        expect(dialog).toHaveTextContent(
            'You then get a 6-digit code to tell them by voice.',
        );
        expect(post).not.toHaveBeenCalled();
    });

    it('sends the invitation only after the confirm, with the relation', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/family/g1/invitations');
        expect(post.mock.calls[0]?.[1]).toEqual({
            phone: '+8801712345678',
            confirmed: true,
            relationship: 'sibling',
        });
    });

    // The server requires the relation: asked before the confirm, not refused after the PIN.
    it('asks for the relation before the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        expect(relation()).toBeRequired();

        await user.type(
            screen.getByRole('textbox', { name: /Their mobile number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
        expect(relation()).toHaveAccessibleDescription(
            /This field is needed to continue\./,
        );

        await user.selectOptions(relation(), 'sibling');
        expect(relation()).not.toHaveAttribute('aria-invalid');
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(screen.getByRole('alertdialog')).toBeVisible();
    });

    it('"Change the number" sends nothing and goes back to the form', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Change the number',
            }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('shows the send as busy and sends it once', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);

        const send = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Send invitation' },
        );

        await user.click(send);
        expect(send).toHaveAttribute('aria-busy', 'true');
        await user.click(send);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('asks for the second step when the server wants it, then sends the same again', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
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

        expect(post.mock.calls[2]?.[0]).toBe('/app/family/g1/invitations');
        expect(post.mock.calls[2]?.[1]).toEqual({
            phone: '+8801712345678',
            confirmed: true,
            relationship: 'sibling',
        });
    });

    it('closes the confirm and empties the form when the invitation went out', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        await typeNumber(user);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );

        const callbacks = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            callbacks.onSuccess?.(pageWith(null));
            callbacks.onFinish?.();
        });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /Their mobile number/ }),
        ).toHaveValue('');
    });

    it('lists a waiting invitation with the masked number only and cancels it after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...props} />);

        const row = screen.getByText('********678').closest('li');

        expect(row).not.toBeNull();
        expect(within(row as HTMLElement).getByText('Waiting')).toBeVisible();
        expect(
            within(row as HTMLElement).getByText('Brother or sister'),
        ).toBeVisible();

        await user.click(
            within(row as HTMLElement).getByRole('button', {
                name: /Cancel invitation/,
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Cancel the invitation to ********678?',
        });

        expect(dialog).toHaveTextContent(
            'The person can no longer accept it. You can send a new one.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Cancel invitation' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/family/invitations/i1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });

    it('shows the refusal of the number from the server on the field', () => {
        signedIn(
            {
                errors: {
                    phone: "This is your own number. Enter the other person's number.",
                },
            },
            '/app/family/invite',
        );
        renderKit(<InviteAdult {...props} />);

        const field = screen.getByRole('textbox', {
            name: /Their mobile number/,
        });

        expect(field).toHaveAttribute('aria-invalid', 'true');
        expect(field).toHaveAccessibleDescription(
            /This is your own number\. Enter the other person's number\./,
        );
    });

    it('shows a refusal of the whole invitation and the cool-off', () => {
        signedIn(
            {
                errors: {
                    form: 'This family is full. Remove someone before you add a new member.',
                },
            },
            '/app/family/invite',
        );
        renderKit(
            <InviteAdult
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain(
            'This family is full. Remove someone before you add a new member.',
        );
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });
});

describe('invite a family adult: the code', () => {
    it('shows the code once, read out, and keeps it out of title, URL and stores', () => {
        const { rerender } = renderKit(
            <InviteAdult {...props} issuedCode="481205" />,
        );

        const box = screen
            .getByText('Invitation sent')
            .closest('[role="status"]');

        expect(box).not.toBeNull();
        expect(within(box as HTMLElement).getByText('481205')).toBeVisible();
        expect(
            within(box as HTMLElement).getByText(
                'Tell this code to the person you invited. They type it to accept.',
            ),
        ).toBeVisible();
        // Once on the page, and not in the page title (AccountPage puts the same words in <title>).
        expect(document.body.textContent?.split('481205')).toHaveLength(2);
        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe(
            'Invite a family adult',
        );
        expect(window.location.href).not.toContain('481205');
        expect(stored(window.localStorage)).not.toContain('481205');
        expect(stored(window.sessionStorage)).not.toContain('481205');
        expect(document.cookie).not.toContain('481205');
        expect(post).not.toHaveBeenCalled();
        expect(visit).not.toHaveBeenCalled();

        // The next page has no code: nothing of it stays on the screen.
        rerender(<InviteAdult {...props} />);
        expect(document.body).not.toHaveTextContent('481205');
    });

    it('shows no code box without a code', () => {
        renderKit(<InviteAdult {...props} />);

        expect(screen.queryByText('Invitation sent')).toBeNull();
        expect(screen.queryByText('Invitation code')).toBeNull();
    });
});
