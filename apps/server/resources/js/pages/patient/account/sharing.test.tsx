// PA-91 Privacy and sharing (plan-WP-08 decisions 17, 18, 22 and 46, RL-04): per adult of a common
// family group, what the person shares; a caregiver's grants shown but changed only in the link;
// hidden items with "Show again". The save is a full replacement sent with the set version.
// Sharing more is confirmed first (it hands a record over) and may ask for the second step;
// sharing less is sent at once. Showing a hidden item again is confirmed too.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    looks,
    signedIn,
    stepUp,
    tabs,
    useLooks,
    wear,
} from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { SharingPageProps } from '@/types/accounts-pages';
import Sharing from './sharing';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: SharingPageProps = {
    tabs,
    person: { personId: 'p1', name: 'Rahima Begum' },
    version: 'v7',
    grantees: [
        { userId: 'u2', name: 'Karim Uddin', scopes: ['profile', 'bookings'] },
        { userId: 'u3', name: 'Salma Khatun', scopes: [] },
    ],
    caregivers: [
        {
            linkId: 'l1',
            name: 'Farid Ahmed',
            scopes: ['consults', 'payments'],
            // The last second of 01/03/2027 in Dhaka.
            validUntil: '2027-03-01T17:59:59Z',
            url: '/app/caregiver-links/l1',
        },
    ],
    hidden: [
        {
            ruleId: 'r1',
            itemType: 'prescription',
            itemId: 'x1',
            hiddenFrom: { id: 'u2', name: 'Karim Uddin' },
            hiddenAt: '2026-12-04T06:00:00Z',
            unhideUrl: '/app/people/p1/hidden/r1',
        },
        {
            ruleId: 'r2',
            itemType: 'vault_item',
            itemId: 'x2',
            hiddenFrom: null,
            hiddenAt: '2026-12-05T06:00:00Z',
            unhideUrl: '/app/people/p1/hidden/r2',
        },
    ],
    stepUp,
    problem: null,
    actions: {
        save: '/app/people/p1/sharing',
        back: '/app/account',
    },
};

const empty: SharingPageProps = {
    ...props,
    grantees: [],
    caregivers: [],
    hidden: [],
};

/** The same page after another manager saved: the next version, another set. */
const newer: SharingPageProps = {
    ...props,
    version: 'v8',
    grantees: [
        { userId: 'u2', name: 'Karim Uddin', scopes: ['profile'] },
        { userId: 'u3', name: 'Salma Khatun', scopes: ['prescriptions'] },
    ],
};

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onFinish?: () => void;
};

function pageWith(problem: { code: string } | null): Page {
    return { props: { errors: {}, problem } } as unknown as Page;
}

function visitOptions(index: number) {
    return (visit.mock.calls[index]?.[1] ?? {}) as Callbacks & {
        method?: string;
        data?: unknown;
    };
}

/** The ticks of one family adult. */
function ticksOf(name: string): HTMLElement {
    return screen.getByRole('group', { name: `Share with ${name}` });
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/people/p1/sharing');
});

describe.each(looks)('sharing page, %s, %s', (locale, theme) => {
    it('has no axe violation, filled and empty', async () => {
        wear(theme);

        const first = renderKit(<Sharing {...props} />, { locale });

        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(<Sharing {...empty} />, { locale });

        await expectNoAxeViolations(second.container);
    });

    it('has no axe violation in the "share more" dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        const words = messagesFor(locale);
        renderKit(<Sharing {...props} />, { locale });

        await user.click(
            within(
                screen.getByRole('group', {
                    name: words['accounts.sharing.family.with'].replace(
                        '{name}',
                        'Salma Khatun',
                    ),
                }),
            ).getByRole('checkbox', {
                name: words['accounts.scopes.prescriptions'],
            }),
        );
        await user.click(
            screen.getByRole('button', {
                name: words['accounts.sharing.save'],
            }),
        );
        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('sharing page', () => {
    it('shows the six things to share for each family adult, ticked as shared', () => {
        renderKit(<Sharing {...props} />);

        const karim = ticksOf('Karim Uddin');

        expect(within(karim).getAllByRole('checkbox')).toHaveLength(6);
        expect(
            within(karim).getByRole('checkbox', {
                name: 'See name, age and sex',
            }),
        ).toBeChecked();
        expect(
            within(karim).getByRole('checkbox', { name: 'See my consults' }),
        ).toBeChecked();
        expect(
            within(karim).getByRole('checkbox', { name: 'See prescriptions' }),
        ).not.toBeChecked();

        for (const box of within(ticksOf('Salma Khatun')).getAllByRole(
            'checkbox',
        )) {
            expect(box).not.toBeChecked();
        }
    });

    it('an adult who is switched off: the name with "Not in use now", only what they hold, and a save keeps it', async () => {
        const user = userEvent.setup();
        renderKit(
            <Sharing
                {...props}
                grantees={[
                    {
                        userId: 'u2',
                        name: 'Karim Uddin',
                        notInUse: true,
                        scopes: ['profile', 'bookings'],
                    },
                    {
                        userId: 'u3',
                        name: 'Salma Khatun',
                        notInUse: false,
                        scopes: ['payments'],
                    },
                ]}
            />,
        );

        const karim = within(ticksOf('Karim Uddin'));

        expect(karim.getByText('Not in use now')).toBeVisible();
        expect(
            karim.getAllByRole('checkbox').map((box) => box.ariaChecked),
        ).toEqual(['true', 'true']);
        expect(
            within(ticksOf('Salma Khatun')).queryByText('Not in use now'),
        ).toBeNull();
        expect(
            within(ticksOf('Salma Khatun')).getAllByRole('checkbox'),
        ).toHaveLength(6);

        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'Pay',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));

        expect(visitOptions(0).data).toEqual({
            grants: { u2: ['profile', 'bookings'], u3: [] },
            version: 'v7',
        });
    });

    it('a caregiver who is switched off: the name with "Not in use now", and the way to remove the link instead of changing it', () => {
        renderKit(
            <Sharing
                {...props}
                caregivers={props.caregivers.map((row) => ({
                    ...row,
                    notInUse: true,
                    url: '/app/caregivers',
                }))}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Farid Ahmed' }),
        ).toBeVisible();
        expect(screen.getByText('Not in use now')).toBeVisible();
        expect(
            screen.queryByRole('link', {
                name: 'Change the link with Farid Ahmed',
            }),
        ).toBeNull();
        expect(
            screen.getByRole('link', {
                name: 'Remove the link with Farid Ahmed on the Caregivers page',
            }),
        ).toHaveAttribute('href', '/app/caregivers');
    });

    it('sharing less is sent at once: a PUT with every adult and the version', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        await user.click(
            within(ticksOf('Karim Uddin')).getByRole('checkbox', {
                name: 'See my consults',
            }),
        );

        const save = screen.getByRole('button', { name: 'Save sharing' });

        await user.click(save);

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p1/sharing');
        expect(visitOptions(0).method).toBe('put');
        expect(visitOptions(0).data).toEqual({
            grants: { u2: ['profile'], u3: [] },
            version: 'v7',
        });

        // Saving: busy, and a second press sends nothing.
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('sharing more says who will see what, and sends nothing before the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'See prescriptions',
            }),
        );
        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'See health records',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));

        const dialog = screen.getByRole('alertdialog', {
            name: 'Share more of the record of Rahima Begum?',
        });

        expect(dialog).toHaveTextContent(
            'After you save, these people can see or do more:',
        );
        expect(
            within(dialog)
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Salma Khatun: See prescriptions, See health records']);
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Go back' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(visit).not.toHaveBeenCalled();
    });

    it('after the confirm the whole set is sent with the version', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'See prescriptions',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Yes, share',
            }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visitOptions(0).method).toBe('put');
        expect(visitOptions(0).data).toEqual({
            grants: { u2: ['profile', 'bookings'], u3: ['prescriptions'] },
            version: 'v7',
        });

        act(() => {
            visitOptions(0).onSuccess?.(pageWith(null));
            visitOptions(0).onFinish?.();
        });
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('sharing more asks for the second step when the server wants it, then sends the same set', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'Pay',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Yes, share',
            }),
        );
        act(() => {
            visitOptions(0).onSuccess?.(pageWith({ code: 'step_up_required' }));
            visitOptions(0).onFinish?.();
        });

        // Only the step-up dialog is open now.
        const dialog = await screen.findByRole('alertdialog');

        expect(dialog).toHaveTextContent(
            'You will not be asked again for 10 minutes.',
        );
        await user.type(dialog.querySelector('input')!, '482913');
        expect(post.mock.calls[0]?.[0]).toBe('/app/step-up');
        expect(post.mock.calls[0]?.[1]).toEqual({ pin: '482913' });
        act(() => {
            (post.mock.calls[0]![2] as Callbacks).onSuccess?.(pageWith(null));
        });

        expect(visit).toHaveBeenCalledTimes(2);
        expect(visit.mock.calls[1]?.[0]).toBe('/app/people/p1/sharing');
        expect(visitOptions(1).data).toEqual({
            grants: { u2: ['profile', 'bookings'], u3: ['payments'] },
            version: 'v7',
        });
    });

    // The ticks and the version they were read with are ONE snapshot (decision 8): fresh props that
    // arrive while the form keeps its state (another action on the page, a step-up repeat) must
    // never put a new version beside old ticks, or the save would overwrite another manager's
    // change without a stale_write.
    it('sends the version the ticks were read with, even after fresh props arrived', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Sharing {...props} />);

        rerender(<Sharing {...newer} />);

        // The form still shows what it was opened with.
        expect(
            within(ticksOf('Karim Uddin')).getByRole('checkbox', {
                name: 'See my consults',
            }),
        ).toBeChecked();

        await user.click(screen.getByRole('button', { name: 'Save sharing' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visitOptions(0).data).toEqual({
            grants: { u2: ['profile', 'bookings'], u3: [] },
            version: 'v7',
        });
    });

    it('takes the new version and ticks only after its own save went through', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Sharing {...props} />);

        await user.click(screen.getByRole('button', { name: 'Save sharing' }));
        expect(visitOptions(0).data).toMatchObject({ version: 'v7' });

        // The server took the save: the page comes back with the next version and set.
        act(() => {
            visitOptions(0).onSuccess?.({
                props: { ...newer, errors: {}, problem: null },
            } as unknown as Page);
            visitOptions(0).onFinish?.();
        });
        rerender(<Sharing {...newer} />);

        expect(
            within(ticksOf('Karim Uddin')).getByRole('checkbox', {
                name: 'See my consults',
            }),
        ).not.toBeChecked();
        expect(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'See prescriptions',
            }),
        ).toBeChecked();

        await user.click(screen.getByRole('button', { name: 'Save sharing' }));

        expect(visit).toHaveBeenCalledTimes(2);
        expect(visitOptions(1).data).toEqual({
            grants: { u2: ['profile'], u3: ['prescriptions'] },
            version: 'v8',
        });
    });

    it('measures "sharing more" against what the form was opened with', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<Sharing {...props} />);

        // Fresh props say Salma already has prescriptions; this form was opened without them.
        rerender(<Sharing {...newer} />);
        await user.click(
            within(ticksOf('Salma Khatun')).getByRole('checkbox', {
                name: 'See prescriptions',
            }),
        );
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));

        expect(
            within(screen.getByRole('alertdialog'))
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Salma Khatun: See prescriptions']);
        expect(visit).not.toHaveBeenCalled();
    });

    it('shows what a caregiver may do, read-only, with the way to the link', () => {
        renderKit(<Sharing {...props} />);

        const card = screen.getByRole('region', { name: 'Caregivers' });

        expect(within(card).getByText('Farid Ahmed')).toBeVisible();
        expect(
            within(
                within(card).getByRole('list', {
                    name: 'What they may see and do',
                }),
            )
                .getAllByRole('listitem')
                .map((item) => item.textContent),
        ).toEqual(['Join calls', 'Pay']);
        expect(within(card).getByText('Until 01/03/2027')).toBeVisible();
        expect(within(card).queryByRole('checkbox')).toBeNull();
        expect(
            within(card).getByRole('link', {
                name: 'Change the link with Farid Ahmed',
            }),
        ).toHaveAttribute('href', '/app/caregiver-links/l1');
    });

    it('lists hidden items: what kind, hidden from whom, since when', () => {
        renderKit(<Sharing {...props} />);

        const rows = within(
            screen.getByRole('region', { name: 'Hidden' }),
        ).getAllByRole('listitem');

        expect(rows).toHaveLength(2);
        expect(rows[0]).toHaveTextContent('Prescription');
        expect(rows[0]).toHaveTextContent('Hidden from Karim Uddin');
        expect(rows[0]).toHaveTextContent('Hidden on 04/12/2026');
        expect(rows[1]).toHaveTextContent('Health record');
        expect(rows[1]).toHaveTextContent('Hidden from everyone else');
    });

    it('says beside a hidden number, and only there, that the picture of its paper still shows it', () => {
        const picture = messagesFor('en')['accounts.sharing.hidden.picture'];
        const view = renderKit(<Sharing {...props} />);
        expect(screen.queryByText(picture)).not.toBeInTheDocument();
        view.unmount();

        renderKit(
            <Sharing
                {...props}
                hidden={[{ ...props.hidden[0]!, itemType: 'observation' }]}
            />,
        );
        expect(screen.getByText(picture)).toBeInTheDocument();
    });

    it('"Show again" says who will see it, and shows it with a DELETE after the confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        const rows = within(
            screen.getByRole('region', { name: 'Hidden' }),
        ).getAllByRole('listitem');

        await user.click(
            within(rows[0]).getByRole('button', { name: 'Show again' }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Show this again?',
        });

        expect(dialog).toHaveTextContent(
            'Karim Uddin will be able to see it again.',
        );
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Show again' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p1/hidden/r1');
        expect(visitOptions(0).method).toBe('delete');
    });

    // Showing again widens who reads health data: the server asks for a fresh second step.
    it('"Show again" waits for the PIN, then goes out once, and says nothing before the yes', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        // An open dialog hides the page behind it from screen readers: `hidden` still finds the row.
        const item = () =>
            within(
                screen.getByRole('region', { name: 'Hidden', hidden: true }),
            ).getAllByRole('listitem', { hidden: true })[0];

        await user.click(
            within(item()).getByRole('button', { name: 'Show again' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Show again',
            }),
        );
        act(() => {
            visitOptions(0).onSuccess?.(pageWith({ code: 'step_up_required' }));
            visitOptions(0).onFinish?.();
        });

        // One dialog: the PIN. The item is still hidden and nobody says otherwise.
        expect(screen.getAllByRole('alertdialog')).toHaveLength(1);
        expect(screen.queryByText('Show this again?')).toBeNull();
        expect(item()).toHaveTextContent('Hidden from Karim Uddin');
        expect(screen.queryByText('Your changes are saved.')).toBeNull();

        await user.type(
            screen.getByRole('alertdialog').querySelector('input')!,
            '482913',
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(stepUp.url);
        expect(visit).toHaveBeenCalledTimes(1);

        const pin = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            pin.onSuccess?.(pageWith(null));
            pin.onFinish?.();
        });

        expect(visit).toHaveBeenCalledTimes(2);
        expect(visit.mock.calls[1]?.[0]).toBe('/app/people/p1/hidden/r1');
        expect(visitOptions(1).method).toBe('delete');

        act(() => {
            visitOptions(1).onSuccess?.(pageWith(null));
            visitOptions(1).onFinish?.();
        });

        expect(visit).toHaveBeenCalledTimes(2);
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('says beforehand that showing again asks for the PIN or code', () => {
        renderKit(<Sharing {...props} />);

        expect(
            screen.getByText(
                'You hide an item on its own page. Here you can show it again. That asks for your PIN or code.',
            ),
        ).toBeVisible();
    });

    it('says who sees an item hidden from everyone when it is shown again', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...props} />);

        const rows = within(
            screen.getByRole('region', { name: 'Hidden' }),
        ).getAllByRole('listitem');

        await user.click(
            within(rows[1]).getByRole('button', { name: 'Show again' }),
        );

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'Everyone you share this kind of record with will be able to see it again.',
        );
    });

    it('says so when there is nobody to share with, no caregiver and nothing hidden', () => {
        renderKit(<Sharing {...empty} />);

        expect(
            screen.getByText(
                'There is no other adult in your family group to share with.',
            ),
        ).toBeVisible();
        expect(screen.getByText('Nothing is hidden.')).toBeVisible();
        expect(screen.queryByRole('region', { name: 'Caregivers' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Save sharing' }),
        ).toBeNull();
    });

    it('shows a refusal of the grants, the cool-off and a refusal of the whole form', () => {
        signedIn(
            {
                errors: {
                    grants: 'You cannot share with this person.',
                    form: 'This person is no longer in your family.',
                },
            },
            '/app/people/p1/sharing',
        );
        renderKit(
            <Sharing
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain('You cannot share with this person.');
        expect(alerts).toContain('This person is no longer in your family.');
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });

    it('speaks Bangla', () => {
        renderKit(<Sharing {...props} />, { locale: 'bn' });

        const words = messagesFor('bn');

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            words['accounts.sharing.title'],
        );
        expect(words['accounts.sharing.title']).not.toBe(
            messagesFor('en')['accounts.sharing.title'],
        );
        expect(screen.getByRole('region', { name: 'লুকানো' })).toBeVisible();
    });
});

describe('sharing page, its tab', () => {
    it('has the page title, marks the sharing tab as the current page and names the person', () => {
        renderKit(<Sharing {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Privacy and sharing',
        );
        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Privacy and sharing');
        expect(
            screen.getByText(
                /other people may see of the record of Rahima Begum/,
            ),
        ).toBeVisible();
        expect(screen.getByRole('link', { name: 'Go back' })).toHaveAttribute(
            'href',
            '/app/account',
        );
    });
});
