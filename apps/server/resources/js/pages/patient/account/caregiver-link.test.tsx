// PA-90 link a caregiver or change a link (plan-WP-08 decisions 21, 22 and 46, FL-40).
// Invite: the number is confirmed once, the ticks say what the caregiver may see and do, the end is
// a preset or "No end date", the `caregiver_link` text is agreed to, and the write names the
// version shown. The invitation code comes back once and is only printed.
// Change: the ticks and the end of a live link (PUT), and "Remove link" (DELETE) after a confirm.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, stepUp, useLooks, wear } from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CaregiverLinkPageProps } from '@/types/accounts-pages';
import CaregiverLink from './caregiver-link';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const invite: CaregiverLinkPageProps = {
    person: { personId: 'p1', name: 'Rahima Begum' },
    link: null,
    scopesOffered: [
        'bookings',
        'consults',
        'consult_on_behalf',
        'prescriptions',
        'vault_all',
        'payments',
        'act_for',
    ],
    endPresetsDays: [30, 90, 365],
    document: {
        key: 'caregiver_link',
        version: 3,
        locale: 'en',
        required: true,
        title: 'Sharing with a caregiver',
        body: [
            'Your caregiver sees what you tick.',
            'You can end it any time.',
        ],
        isDraft: true,
    },
    issuedCode: null,
    stepUp,
    problem: null,
    actions: {
        submit: '/app/people/p1/caregivers',
        remove: null,
        back: '/app/caregivers',
    },
};

const change: CaregiverLinkPageProps = {
    ...invite,
    link: {
        linkId: 'l1',
        caregiverName: 'Karim Uddin',
        scopes: ['bookings', 'consults'],
        formClosed: false,
        // The last second of 01/03/2027 in Dhaka.
        validUntil: '2027-03-01T17:59:59Z',
        acceptedAt: '2026-12-01T06:00:00Z',
    },
    document: null,
    actions: {
        submit: '/app/caregiver-links/l1',
        remove: '/app/caregiver-links/l1',
        back: '/app/caregivers',
    },
};

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

function pageWith(problem: { code: string } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

/** Calls a callback of the router.post call number `index`. */
function answerPost(index: number, run: (callbacks: Callbacks) => void) {
    const callbacks = (post.mock.calls[index]?.[2] ?? {}) as Callbacks;
    act(() => run(callbacks));
}

function visitOptions(index: number) {
    return (visit.mock.calls[index]?.[1] ?? {}) as Callbacks & {
        method?: string;
        data?: unknown;
    };
}

/** Fills the invite form with a valid number, two ticks, "No end date" and the agreement. */
async function fill(user: ReturnType<typeof userEvent.setup>) {
    await user.type(
        screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
        '01712345678',
    );
    await user.click(
        screen.getByRole('checkbox', {
            name: 'Book consults, see them, and read and hear what is told to the doctor',
        }),
    );
    await user.click(screen.getByRole('checkbox', { name: 'Join calls' }));
    await user.click(screen.getByRole('radio', { name: 'No end date' }));
    await user.click(
        screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
    );
}

const sent = {
    phone: '+8801712345678',
    confirmed: true,
    scopes: ['bookings', 'consults'],
    end_preset_days: null,
    versions: { caregiver_link: 3 },
    shownLocale: 'en',
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p1/caregivers/new');
});

describe.each(looks)('caregiver link page, %s, %s', (locale, theme) => {
    it('has no axe violation: the invite form, empty and with its errors', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { container } = renderKit(<CaregiverLink {...invite} />, {
            locale,
        });

        await expectNoAxeViolations(container);
        await user.click(
            screen.getByRole('button', {
                name: messagesFor(locale)['accounts.caregiver_link.send'],
            }),
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation: the change form, the code, the remove dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        const { container } = renderKit(
            <CaregiverLink {...change} issuedCode="481205" />,
            { locale },
        );

        await expectNoAxeViolations(container);
        await user.click(
            screen.getByRole('button', {
                name: messagesFor(locale)['accounts.caregiver_link.remove'],
            }),
        );
        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('caregiver link page, invite', () => {
    it('names the page and the person, with the way back', () => {
        renderKit(<CaregiverLink {...invite} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Link a caregiver',
        );
        expect(screen.getByText(/the care of Rahima Begum/)).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Back to caregivers' }),
        ).toHaveAttribute('href', '/app/caregivers');
    });

    it('offers the ticks the server offers, none ticked, and no "See recordings" when it is off', () => {
        renderKit(<CaregiverLink {...invite} />);

        const group = screen.getByRole('group', {
            name: 'What they may see and do',
        });

        expect(within(group).getAllByRole('checkbox')).toHaveLength(7);

        for (const box of within(group).getAllByRole('checkbox')) {
            expect(box).not.toBeChecked();
        }

        expect(
            screen.queryByRole('checkbox', { name: 'See recordings' }),
        ).toBeNull();
    });

    it('offers each end preset in days and "No end date", none chosen', () => {
        renderKit(<CaregiverLink {...invite} />);

        const radios = within(
            screen.getByRole('radiogroup', { name: /How long/ }),
        ).getAllByRole('radio');

        expect(radios).toHaveLength(4);
        expect(
            screen.getByRole('radio', { name: 'For 30 days' }),
        ).toBeVisible();
        expect(
            screen.getByRole('radio', { name: 'For 90 days' }),
        ).toBeVisible();
        expect(
            screen.getByRole('radio', { name: 'For 365 days' }),
        ).toBeVisible();

        for (const radio of radios) {
            expect(radio).not.toBeChecked();
        }
    });

    it('shows the text to agree to, with its draft mark', () => {
        renderKit(<CaregiverLink {...invite} />);

        expect(
            screen.getByRole('heading', { name: 'Sharing with a caregiver' }),
        ).toBeVisible();
        expect(
            screen.getByRole('region', {
                name: 'Text of Sharing with a caregiver',
            }),
        ).toHaveTextContent('Your caregiver sees what you tick.');
        expect(screen.getByText('Draft')).toBeVisible();
    });

    it('asks for what is missing and sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...invite} />);

        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
        ).toHaveAccessibleDescription(/This field is needed to continue\./);
        expect(
            screen.getByRole('radiogroup', { name: /How long/ }),
        ).toHaveAccessibleDescription(/Choose how long the link lasts\./);
        expect(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        ).toHaveAccessibleDescription(/Tick to agree before you send\./);
    });

    it('confirms the number once, saying what will happen, before anything is sent', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...invite} />);

        await fill(user);
        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Is this the right number? +880 1712-345678',
        });

        expect(dialog).toHaveTextContent(
            'We send the invitation to this number and show you a code. Tell them the code. The link starts only when they accept.',
        );
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Change the number' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('sends the invitation with the ticks, the end, `confirmed` and the version shown', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...invite} />);

        await fill(user);
        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );

        const confirm = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Send invitation' },
        );

        await user.click(confirm);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p1/caregivers');
        expect(post.mock.calls[0]?.[1]).toEqual(sent);

        // Saving: busy, and a second press sends nothing.
        expect(confirm).toHaveAttribute('aria-busy', 'true');
        await user.click(confirm);
        expect(post).toHaveBeenCalledTimes(1);

        answerPost(0, (callbacks) => {
            callbacks.onSuccess?.(pageWith(null));
            callbacks.onFinish?.();
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('sends the days of a preset, and the consult consent only with the calls', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...invite} />);

        expect(
            screen.getByRole('checkbox', {
                name: 'Give the consult consent for me',
            }),
        ).toBeDisabled();

        await fill(user);
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Give the consult consent for me',
            }),
        );
        await user.click(screen.getByRole('radio', { name: 'For 90 days' }));
        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );

        expect(post.mock.calls[0]?.[1]).toEqual({
            ...sent,
            scopes: ['bookings', 'consults', 'consult_on_behalf'],
            end_preset_days: 90,
        });
    });

    it('asks for the second step when the server wants it, then sends the same invitation again', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...invite} />);

        await fill(user);
        await user.click(
            screen.getByRole('button', { name: 'Send invitation' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Send invitation',
            }),
        );
        answerPost(0, (callbacks) => {
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' }));
            callbacks.onFinish?.();
        });

        // Only the step-up dialog is open now (the number dialog made way).
        const dialog = await screen.findByRole('alertdialog');

        expect(dialog).toHaveTextContent(
            'You will not be asked again for 10 minutes.',
        );
        await user.type(dialog.querySelector('input')!, '482913');

        expect(post.mock.calls[1]?.[0]).toBe('/app/step-up');
        expect(post.mock.calls[1]?.[1]).toEqual({ pin: '482913' });
        answerPost(1, (callbacks) => callbacks.onSuccess?.(pageWith(null)));

        expect(post.mock.calls[2]?.[0]).toBe('/app/people/p1/caregivers');
        expect(post.mock.calls[2]?.[1]).toEqual(sent);
    });

    it('shows the refusal of a field where the field is', () => {
        signedIn(
            {
                errors: {
                    phone: 'This number cannot be invited.',
                    scopes: 'Choose what they may do.',
                },
            },
            '/app/people/p1/caregivers/new',
        );
        renderKit(<CaregiverLink {...invite} />);

        expect(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
        ).toHaveAccessibleDescription(/This number cannot be invited\./);
        expect(
            screen.getByRole('group', { name: 'What they may see and do' }),
        ).toHaveAccessibleDescription(/Choose what they may do\./);
    });

    it('shows the refusal of a changed text at its tick', () => {
        signedIn(
            { errors: { versions: 'The text has changed. Read it again.' } },
            '/app/people/p1/caregivers/new',
        );
        renderKit(<CaregiverLink {...invite} />);

        expect(
            screen.getByRole('checkbox', { name: /I agree \(required\)/ }),
        ).toHaveAccessibleDescription(/The text has changed\. Read it again\./);
    });

    it('shows the cool-off after a PIN reset, and a refusal of the whole form', () => {
        signedIn(
            { errors: { form: 'Too many invitations today.' } },
            '/app/people/p1/caregivers/new',
        );
        renderKit(
            <CaregiverLink
                {...invite}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
        expect(alerts).toContain('Too many invitations today.');
    });

    it('prints the invitation code once and keeps it nowhere', () => {
        const before = document.title;
        const { rerender } = renderKit(
            <CaregiverLink {...invite} issuedCode="481205" />,
        );

        const box = screen
            .getByText('Invitation code')
            .closest<HTMLElement>('[role="status"]')!;

        expect(box).not.toBeNull();
        expect(within(box).getByText('481205')).toBeVisible();
        expect(document.title).toBe(before);
        expect(window.location.href).not.toContain('481205');
        expect(
            JSON.stringify(Object.entries(window.localStorage)),
        ).not.toContain('481205');
        expect(
            JSON.stringify(Object.entries(window.sessionStorage)),
        ).not.toContain('481205');
        expect(document.cookie).not.toContain('481205');

        // The next page has no code: nothing of it stays on the screen.
        rerender(<CaregiverLink {...invite} issuedCode={null} />);
        expect(document.body).not.toHaveTextContent('481205');
    });

    it('speaks Bangla', () => {
        renderKit(<CaregiverLink {...invite} />, { locale: 'bn' });

        expect(
            screen.getByRole('radio', { name: 'কোনো শেষ তারিখ নেই' }),
        ).toBeVisible();
        expect(
            screen.getByRole('checkbox', {
                name: 'পরামর্শ বুক করা, সেগুলো দেখা, আর ডাক্তারকে যা জানানো হয় তা পড়া ও শোনা',
            }),
        ).toBeVisible();
    });
});

describe('caregiver link page, change', () => {
    beforeEach(() => {
        signedIn({}, '/app/caregiver-links/l1');
    });

    it('shows the link as it is: who, for whom, since when, the ticks and the end', () => {
        renderKit(<CaregiverLink {...change} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Caregiver link',
        );
        expect(
            screen.getByText(
                'Karim Uddin is a caregiver for Rahima Begum since 01/12/2026.',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('checkbox', {
                name: 'Book consults, see them, and read and hear what is told to the doctor',
            }),
        ).toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Join calls' }),
        ).toBeChecked();
        expect(screen.getByRole('checkbox', { name: 'Pay' })).not.toBeChecked();
        expect(
            screen.getByRole('radio', { name: 'Keep: until 01/03/2027' }),
        ).toBeChecked();
        // No number and no text to agree to when a link is changed.
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByRole('checkbox', { name: /I agree/ })).toBeNull();
    });

    it('says beside the tick for booking why the form stays closed on an older link', async () => {
        const user = userEvent.setup();
        const why = /end this link and invite Karim Uddin again/;
        const { unmount } = renderKit(<CaregiverLink {...change} />);
        expect(screen.queryByText(why)).toBeNull();
        unmount();

        renderKit(
            <CaregiverLink
                {...change}
                link={{ ...change.link!, formClosed: true }}
            />,
        );
        expect(screen.getByText(why)).toBeVisible();

        // Without booking there is no form to speak of.
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Book consults, see them, and read and hear what is told to the doctor',
            }),
        );
        expect(screen.queryByText(why)).toBeNull();
    });

    it('saves the ticks with a PUT and leaves the end alone when it is kept', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...change} />);

        await user.click(screen.getByRole('checkbox', { name: 'Pay' }));
        await user.click(screen.getByRole('checkbox', { name: 'Join calls' }));

        const save = screen.getByRole('button', { name: 'Save changes' });

        await user.click(save);

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/caregiver-links/l1');
        expect(visitOptions(0).method).toBe('put');
        expect(visitOptions(0).data).toEqual({
            scopes: ['bookings', 'payments'],
        });
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('sends a new end: the days of a preset, or null for "No end date"', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...change} />);

        await user.click(screen.getByRole('radio', { name: 'For 365 days' }));
        await user.click(screen.getByRole('button', { name: 'Save changes' }));

        expect(visitOptions(0).data).toEqual({
            scopes: ['bookings', 'consults'],
            end_preset_days: 365,
        });
        act(() => visitOptions(0).onFinish?.());

        await user.click(screen.getByRole('radio', { name: 'No end date' }));
        await user.click(screen.getByRole('button', { name: 'Save changes' }));

        expect(visitOptions(1).data).toEqual({
            scopes: ['bookings', 'consults'],
            end_preset_days: null,
        });
    });

    it('a link with no end date starts on "No end date" and has nothing to keep', () => {
        renderKit(
            <CaregiverLink
                {...change}
                link={{ ...change.link!, validUntil: null }}
            />,
        );

        expect(
            screen.getByRole('radio', { name: 'No end date' }),
        ).toBeChecked();
        expect(screen.queryByRole('radio', { name: /Keep/ })).toBeNull();
    });

    it('says what removing the link does and removes it with a DELETE after the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...change} />);

        await user.click(screen.getByRole('button', { name: 'Remove link' }));

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove the link with Karim Uddin?',
        });

        expect(dialog).toHaveTextContent(
            'Karim Uddin will no longer see or do anything for Rahima Begum. This starts at once. You can link them again later.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Remove link' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/caregiver-links/l1');
        expect(visitOptions(0).method).toBe('delete');
    });

    it('widening asks for the second step, then sends the same change again', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...change} />);

        await user.click(screen.getByRole('checkbox', { name: 'Pay' }));
        await user.click(screen.getByRole('button', { name: 'Save changes' }));
        act(() => {
            visitOptions(0).onSuccess?.(pageWith({ code: 'step_up_required' }));
            visitOptions(0).onFinish?.();
        });

        const dialog = await screen.findByRole('alertdialog');

        await user.type(dialog.querySelector('input')!, '482913');
        expect(post.mock.calls[0]?.[0]).toBe('/app/step-up');
        answerPost(0, (callbacks) => callbacks.onSuccess?.(pageWith(null)));

        expect(visit).toHaveBeenCalledTimes(2);
        expect(visit.mock.calls[1]?.[0]).toBe('/app/caregiver-links/l1');
        expect(visitOptions(1).data).toEqual({
            scopes: ['bookings', 'consults', 'payments'],
        });
    });
});
