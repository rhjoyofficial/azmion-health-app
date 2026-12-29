// PA-90 Caregivers (plan-WP-08 decisions 21 and 22, WB-27 caregivers tab): the links I gave, the
// invitations that wait, the people I care for, and "Link a caregiver" for each person I manage.
// Ending a link or cancelling an invitation is confirmed first, in words that say what will happen;
// it is a DELETE to the URL of that row and needs no step-up (narrowing is always one confirm).
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, tabs, useLooks, wear } from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CaregiversPageProps, Relationship } from '@/types/accounts-pages';
import Caregivers from './caregivers';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const me = { personId: 'p1', name: 'Rahima Begum' };
const child = { personId: 'p2', name: 'Nusrat Jahan' };

const props: CaregiversPageProps = {
    tabs,
    given: [
        {
            linkId: 'l1',
            person: me,
            caregiverName: 'Karim Uddin',
            scopes: ['bookings', 'consults'],
            formClosed: false,
            // 18:00 UTC = 00:00 the next day in Dhaka.
            validUntil: '2027-03-01T17:59:59Z',
            acceptedAt: '2026-12-01T06:00:00Z',
            url: '/app/caregiver-links/l1',
            removeUrl: '/app/caregiver-links/l1',
        },
        {
            linkId: 'l2',
            person: child,
            caregiverName: 'Salma Khatun',
            scopes: [],
            formClosed: false,
            validUntil: null,
            acceptedAt: '2026-12-05T06:00:00Z',
            url: '/app/caregiver-links/l2',
            removeUrl: '/app/caregiver-links/l2',
        },
    ],
    pending: [
        {
            invitationId: 'i1',
            person: me,
            phoneMasked: '*******678',
            scopes: ['prescriptions'],
            linkValidUntil: null,
            expiresAt: '2026-12-25T06:00:00Z',
            cancelUrl: '/app/invitations/i1',
        },
    ],
    caringFor: [
        {
            linkId: 'l9',
            person: { personId: 'p9', name: 'Farid Ahmed' },
            scopes: ['vault_all', 'payments'],
            formClosed: false,
            validUntil: null,
            personUrl: '/app/people/p9',
            removeUrl: '/app/caregiver-links/l9',
        },
    ],
    formerCaringFor: [],
    people: [
        { ...me, inviteUrl: '/app/people/p1/caregivers/new' },
        { ...child, inviteUrl: '/app/people/p2/caregivers/new' },
    ],
};

const empty: CaregiversPageProps = {
    tabs,
    given: [],
    pending: [],
    caringFor: [],
    formerCaringFor: [],
    people: [{ ...me, inviteUrl: '/app/people/p1/caregivers/new' }],
};

type Callbacks = { onFinish?: () => void; onSuccess?: (page: unknown) => void };

/** The options of the `index`-th router.visit call (DELETE goes through visit). */
function visitOptions(index: number) {
    return (visit.mock.calls[index]?.[1] ?? {}) as Callbacks & {
        method?: string;
        data?: unknown;
    };
}

/** The list row whose heading is `name` (a caregiver, a masked number, a person cared for). */
function row(name: string): HTMLElement {
    const item = screen.getByRole('heading', { name }).closest('li');

    if (item === null) {
        throw new Error(`No list row with the heading ${name}`);
    }

    return item;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/caregivers');
});

describe.each(looks)('caregivers page, %s, %s', (locale, theme) => {
    it('has no axe violation, filled', async () => {
        wear(theme);

        const { container } = renderKit(<Caregivers {...props} />, { locale });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation, empty, and in the remove dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        const first = renderKit(<Caregivers {...empty} />, { locale });

        await expectNoAxeViolations(first.container);
        first.unmount();

        renderKit(<Caregivers {...props} />, { locale });
        await user.click(within(row('Karim Uddin')).getByRole('button'));
        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

// plan-WP-08 decision 48: agreed to before the text named the form and the recording. Both sides read why, and what to do.
describe('a link agreed to on the older text', () => {
    it('tells the person to end the link and invite again', () => {
        const [first, second] = props.given;
        renderKit(
            <Caregivers
                {...props}
                given={[{ ...first!, formClosed: true }, second!]}
            />,
        );

        expect(row('Karim Uddin')).toHaveTextContent(
            'end this link and invite Karim Uddin again',
        );
        expect(row('Salma Khatun')).not.toHaveTextContent('end this link');
    });

    it('tells the caregiver who can open it', () => {
        renderKit(
            <Caregivers
                {...props}
                caringFor={[{ ...props.caringFor[0]!, formClosed: true }]}
            />,
        );

        expect(row('Farid Ahmed')).toHaveTextContent(
            'Farid Ahmed or their family manager ends this link and invites you again',
        );
    });

    it('says nothing of it on a newer link', () => {
        renderKit(<Caregivers {...props} />);

        expect(screen.queryByText(/stay closed|are closed to you/)).toBeNull();
    });
});

// Removed from their family: the caregiver can still end the link, and reads nothing about them.
describe('a link to somebody who is no longer in their family', () => {
    const former = (
        relationship: Relationship | null,
    ): CaregiversPageProps['formerCaringFor'] => [
        {
            linkId: 'l5',
            relationship,
            removeUrl: '/app/caregiver-links/l5',
        },
    ];
    const card = () =>
        within(screen.getByRole('region', { name: 'People you care for' }));

    it.each([
        ['father', 'Father, no longer in the family'],
        ['other', 'A person who is no longer in the family'],
        [null, 'A person who is no longer in the family'],
    ] as const)('shows the relation %s and no way in', (relation, words) => {
        renderKit(<Caregivers {...empty} formerCaringFor={former(relation)} />);

        expect(within(row(words)).queryByRole('link')).toBeNull();
        expect(
            card().queryByText('You are not a caregiver for anyone.'),
        ).toBeNull();
    });

    it('ends the link after a confirm that says which relation it is', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...empty} formerCaringFor={former('father')} />);

        await user.click(card().getByRole('button', { name: 'Remove link' }));

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove this link?',
        });

        expect(dialog).toHaveTextContent(
            'Father, no longer in the family. The link ends at once, and it does not come back if they return to the family.',
        );

        expect(visit).not.toHaveBeenCalled();
        await user.click(
            within(dialog).getByRole('button', { name: 'Remove link' }),
        );

        expect(visit.mock.calls[0]?.[0]).toBe('/app/caregiver-links/l5');
        expect(visitOptions(0).method).toBe('delete');
    });

    it.each(looks)('has no axe violation, %s, %s', async (locale, theme) => {
        wear(theme);

        const { container } = renderKit(
            <Caregivers {...props} formerCaringFor={former('father')} />,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('caregivers page', () => {
    it('is the Caregivers tab of the account area', () => {
        renderKit(<Caregivers {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Caregivers',
        );
        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Caregivers');
    });

    it('offers "Link a caregiver" for each person the viewer manages', () => {
        renderKit(<Caregivers {...props} />);

        expect(
            screen.getByRole('link', {
                name: 'Link a caregiver for Rahima Begum',
            }),
        ).toHaveAttribute('href', '/app/people/p1/caregivers/new');
        expect(
            screen.getByRole('link', {
                name: 'Link a caregiver for Nusrat Jahan',
            }),
        ).toHaveAttribute('href', '/app/people/p2/caregivers/new');
    });

    it('says just "Link a caregiver" when the viewer manages only themself', () => {
        renderKit(<Caregivers {...empty} />);

        expect(
            screen.getByRole('link', { name: 'Link a caregiver' }),
        ).toHaveAttribute('href', '/app/people/p1/caregivers/new');
    });

    it('lists each link I gave: who, for whom, what they may do, until when', () => {
        renderKit(<Caregivers {...props} />);

        const first = row('Karim Uddin');

        expect(within(first).getByText('Karim Uddin')).toBeVisible();
        expect(
            within(first).getByText('Caregiver for Rahima Begum'),
        ).toBeVisible();
        expect(
            within(
                within(first).getByRole('list', {
                    name: 'What they may see and do',
                }),
            )
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual([
            'Book consults, see them, and read and hear what is told to the doctor',
            'Join calls',
        ]);
        // Dhaka time: the last second of 01/03/2027.
        expect(within(first).getByText('Until 01/03/2027')).toBeVisible();
        expect(
            within(first).getByRole('link', {
                name: 'Change the link with Karim Uddin',
            }),
        ).toHaveAttribute('href', '/app/caregiver-links/l1');

        const second = row('Salma Khatun');

        expect(within(second).getByText('No end date')).toBeVisible();
        expect(
            within(second).getByText('Only the name, age and sex'),
        ).toBeVisible();
    });

    it('says what removing a link does, and sends nothing before the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...props} />);

        await user.click(
            within(row('Karim Uddin')).getByRole('button', {
                name: 'Remove link',
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove the link with Karim Uddin?',
        });

        expect(dialog).toHaveTextContent(
            'Karim Uddin will no longer see or do anything for Rahima Begum. This starts at once. You can link them again later.',
        );
        expect(visit).not.toHaveBeenCalled();
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Keep the link' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(visit).not.toHaveBeenCalled();
    });

    it('removes the link with a DELETE to the URL of that link, once', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...props} />);

        await user.click(
            within(row('Karim Uddin')).getByRole('button', {
                name: 'Remove link',
            }),
        );

        const confirm = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Remove link' },
        );

        await user.click(confirm);

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/caregiver-links/l1');
        expect(visitOptions(0).method).toBe('delete');
        // Saving: the button is busy and a second press sends nothing.
        expect(confirm).toHaveAttribute('aria-busy', 'true');
        await user.click(confirm);
        expect(visit).toHaveBeenCalledTimes(1);

        // The server took it: the dialog closes.
        act(() => {
            visitOptions(0).onSuccess?.({ props: { errors: {} } });
            visitOptions(0).onFinish?.();
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('says so when there is no link, no invitation and nobody to care for', () => {
        renderKit(<Caregivers {...empty} />);

        expect(
            screen.getByText('You have not linked a caregiver yet.'),
        ).toBeVisible();
        expect(
            screen.getByText('You are not a caregiver for anyone.'),
        ).toBeVisible();
        expect(
            screen.queryByRole('region', { name: 'Invitations waiting' }),
        ).toBeNull();
    });

    it('shows a refusal of the server', () => {
        signedIn(
            { errors: { form: 'This link has already ended.' } },
            '/app/caregivers',
        );
        renderKit(<Caregivers {...props} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This link has already ended.',
        );
    });

    it('speaks Bangla', () => {
        renderKit(<Caregivers {...props} />, { locale: 'bn' });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'পরিচর্যাকারী',
        );
        expect(
            within(row('Karim Uddin')).getByRole('button', {
                name: messagesFor('bn')['accounts.caregivers.remove'],
            }),
        ).toBeVisible();
        expect(messagesFor('bn')['accounts.caregivers.remove']).not.toBe(
            messagesFor('en')['accounts.caregivers.remove'],
        );
        expect(
            within(row('Salma Khatun')).getByText('কোনো শেষ তারিখ নেই'),
        ).toBeVisible();
    });
});

describe('caregivers page, the two row cases', () => {
    it('lists an invitation that waits, with the masked number, and cancels it after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...props} />);

        const waiting = row('*******678');

        expect(within(waiting).getByText('*******678')).toBeVisible();
        expect(within(waiting).getByText('For Rahima Begum')).toBeVisible();
        expect(
            within(waiting).getByText('The invitation works until 25/12/2026'),
        ).toBeVisible();

        await user.click(
            within(waiting).getByRole('button', { name: 'Cancel invitation' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Cancel the invitation to *******678?',
        });

        expect(dialog).toHaveTextContent(
            'The code you were given stops working. Nobody is linked.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Cancel invitation' }),
        );

        expect(visit.mock.calls[0]?.[0]).toBe('/app/invitations/i1');
        expect(visitOptions(0).method).toBe('delete');
    });

    it('lists the people I care for and lets me end my own link after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...props} />);

        const cared = row('Farid Ahmed');

        expect(
            within(cared).getByRole('link', { name: 'Farid Ahmed' }),
        ).toHaveAttribute('href', '/app/people/p9');
        expect(
            within(
                within(cared).getByRole('list', {
                    name: 'What you may see and do',
                }),
            )
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['See health records', 'Pay']);

        await user.click(
            within(cared).getByRole('button', { name: 'Remove link' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Stop being the caregiver of Farid Ahmed?',
        });

        expect(dialog).toHaveTextContent(
            'You will no longer see or do anything for Farid Ahmed. This starts at once. They can link you again later.',
        );

        await user.click(
            within(dialog).getByRole('button', { name: 'Remove link' }),
        );

        expect(visit.mock.calls[0]?.[0]).toBe('/app/caregiver-links/l9');
        expect(visitOptions(0).method).toBe('delete');
    });
});
