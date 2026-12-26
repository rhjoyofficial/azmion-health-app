// PA-86 Family group (WB-27 family tab, plan-WP-08 decisions 11 to 16, 49 and 50): the groups the
// viewer is an adult of, their members by name only, the waiting invitations, the removed
// dependants that can still be restored, and the three things that remove or hand over (leave,
// remove, make holder), each behind a confirm that says what will happen.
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
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    FamilyGroupView,
    FamilyMemberRow,
    FamilyPageProps,
} from '@/types/accounts-pages';
import Family from './family';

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

function member(over: Partial<FamilyMemberRow>): FamilyMemberRow {
    return {
        memberId: 'm1',
        personId: 'p1',
        name: 'Rahima Begum',
        role: 'holder',
        relationship: null,
        joinedAt: '2026-11-01T04:00:00Z',
        isMe: true,
        consentNeeded: false,
        ownAccountOffered: false,
        url: '/app/account',
        consentUrl: null,
        removeUrl: null,
        makeHolderUrl: null,
        ...over,
    };
}

const group: FamilyGroupView = {
    groupId: 'g1',
    name: "Rahima's family",
    viewerRole: 'holder',
    canManageDependants: true,
    maxMembers: 6,
    memberCount: 5,
    members: [
        member({}),
        member({
            memberId: 'm2',
            personId: 'p2',
            name: 'Karim Uddin',
            role: 'adult',
            relationship: 'spouse',
            isMe: false,
            url: null,
            removeUrl: '/app/family/g1/members/m2',
            makeHolderUrl: '/app/family/g1/holder',
        }),
        member({
            memberId: 'm3',
            personId: 'p3',
            name: 'Nusrat Jahan',
            role: 'dependant',
            relationship: 'daughter',
            isMe: false,
            url: '/app/people/p3',
            consentNeeded: true,
            consentUrl: '/app/people/p3/consents/renew',
            removeUrl: '/app/family/g1/members/m3',
        }),
        member({
            memberId: 'm4',
            personId: 'p4',
            name: 'Farid Ahmed',
            role: 'dependant',
            relationship: 'son',
            isMe: false,
            url: '/app/people/p4',
            ownAccountOffered: true,
            removeUrl: '/app/family/g1/members/m4',
        }),
    ],
    pendingInvitations: [
        {
            invitationId: 'i1',
            phoneMasked: '********678',
            relationship: 'sibling',
            sentAt: '2026-12-20T04:00:00Z',
            expiresAt: '2026-12-27T04:00:00Z',
            cancelUrl: '/app/family/invitations/i1',
        },
    ],
    removed: [
        {
            personId: 'p9',
            name: 'Sumaiya Akter',
            removedAt: '2026-12-10T04:00:00Z',
            restoreUntil: '2027-01-09T04:00:00Z',
            restoreUrl: '/app/family/g1/dependants/p9/restore',
        },
    ],
    lastAdultWithDependants: false,
    actions: {
        leave: '/app/family/g1/members/m1',
        addDependant: '/app/family/g1/dependants/new',
        inviteAdult: '/app/family/invite',
    },
};

const props: FamilyPageProps = {
    tabs,
    groups: [group],
    stepUp,
    problem: null,
    actions: {
        create: '/app/family',
        addDependant: null,
        inviteAdult: null,
        invitations: '/app/invitations',
    },
};

const empty: FamilyPageProps = {
    ...props,
    groups: [],
    actions: {
        ...props.actions,
        addDependant: '/app/family/dependants/new',
        inviteAdult: '/app/family/invite',
    },
};

/** The list row of a member, a waiting invitation or a removed dependant, found by its words. */
function rowOf(text: string): HTMLElement {
    const row = screen.getByText(text).closest('li');

    if (!row) {
        throw new Error(`No list row holds "${text}".`);
    }

    return row;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/family');
});

describe.each(looks)('family page, %s, %s', (locale, theme) => {
    it('has no axe violation with a full group', async () => {
        wear(theme);

        const { container } = renderKit(<Family {...props} />, { locale });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Family group' : 'পরিবার গ্রুপ',
        );
        await expectNoAxeViolations(container);
    });

    it('has no axe violation before the first group', async () => {
        wear(theme);

        const { container } = renderKit(<Family {...empty} />, { locale });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation in the remove dialog', async () => {
        wear(theme);

        const user = userEvent.setup();
        renderKit(<Family {...props} />, { locale });

        await user.click(
            within(rowOf('Karim Uddin')).getByRole('button', {
                name: locale === 'en' ? /Remove from group/ : /গ্রুপ থেকে বাদ দিন/,
            }),
        );

        await expectNoAxeViolations(screen.getByRole('alertdialog'));
    });
});

describe('family page', () => {
    it('marks the Family tab and links to the invitations for the viewer', () => {
        renderKit(<Family {...props} />);

        const nav = screen.getByRole('navigation', { name: 'Account pages' });

        expect(
            within(nav).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Family');
        expect(
            screen.getByRole('link', { name: 'Invitations for me' }),
        ).toHaveAttribute('href', '/app/invitations');
    });

    it('names the group, the role of the viewer and how full it is', () => {
        renderKit(<Family {...props} />);

        const card = screen.getByRole('region', { name: "Rahima's family" });

        expect(within(card).getByText('5 of 6 members')).toBeVisible();
        expect(within(card).getByText('You hold this group')).toBeVisible();
    });

    it('lists the members by name with role and relation, and marks the viewer', () => {
        renderKit(<Family {...props} />);

        expect(
            within(rowOf('Rahima Begum (you)')).getByText('Holder'),
        ).toBeVisible();

        const karim = rowOf('Karim Uddin');

        expect(within(karim).getByText('Adult')).toBeVisible();
        expect(within(karim).getByText('Husband or wife')).toBeVisible();

        const nusrat = rowOf('Nusrat Jahan');

        expect(within(nusrat).getByText('Dependant')).toBeVisible();
        expect(within(nusrat).getByText('Daughter')).toBeVisible();
    });

    it('opens a member page only where the server gave one', () => {
        renderKit(<Family {...props} />);

        expect(
            within(rowOf('Nusrat Jahan')).getByRole('link', {
                name: 'Open the page of Nusrat Jahan',
            }),
        ).toHaveAttribute('href', '/app/people/p3');
        expect(
            within(rowOf('Karim Uddin')).queryByRole('link', {
                name: /Open the page/,
            }),
        ).toBeNull();
    });

    it('leads to the health records of a member only where the server says that they open', () => {
        const [group] = props.groups;
        const [first, second] = group.members;
        renderKit(
            <Family
                {...props}
                groups={[
                    {
                        ...group,
                        members: [
                            {
                                ...first,
                                name: 'Salma Khatun',
                                // Only the records were shared: there is no page of the person.
                                url: null,
                                vaultUrl: '/app/people/p7/vault',
                            },
                            { ...second, vaultUrl: null },
                        ],
                    },
                ]}
            />,
        );

        expect(
            screen
                .getAllByRole('link', { name: /Health records/ })
                .filter((link) => link.closest('main'))
                .map((link) => [link.textContent, link.getAttribute('href')]),
        ).toEqual([
            [
                expect.stringMatching(/Health records.*Salma Khatun/),
                '/app/people/p7/vault',
            ],
        ]);
    });

    it('shows "Consent needed" for a dependant as a link to the consent page', () => {
        renderKit(<Family {...props} />);

        expect(
            within(rowOf('Nusrat Jahan')).getByRole('link', {
                name: 'Consent needed for Nusrat Jahan',
            }),
        ).toHaveAttribute('href', '/app/people/p3/consents/renew');
        expect(
            within(rowOf('Farid Ahmed')).queryByRole('link', {
                name: /Consent needed/,
            }),
        ).toBeNull();
    });

    it('says when a dependant can have an own account', () => {
        renderKit(<Family {...props} />);

        expect(
            within(rowOf('Farid Ahmed')).getByText(
                'Farid Ahmed can now have their own account',
            ),
        ).toBeVisible();
    });

    it('offers "Add dependant" and "Invite a family adult" of the group', () => {
        renderKit(<Family {...props} />);

        expect(
            screen.getByRole('link', { name: 'Add dependant' }),
        ).toHaveAttribute('href', '/app/family/g1/dependants/new');
        expect(
            screen.getByRole('link', { name: 'Invite a family adult' }),
        ).toHaveAttribute('href', '/app/family/invite');
    });

    it('says a full group is full and offers no way to add', () => {
        renderKit(
            <Family
                {...props}
                groups={[
                    {
                        ...group,
                        memberCount: 6,
                        actions: {
                            ...group.actions,
                            addDependant: null,
                            inviteAdult: null,
                        },
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('The family group is full (6 members)'),
        ).toBeVisible();
        expect(
            screen.queryByRole('link', { name: 'Add dependant' }),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Invite a family adult' }),
        ).toBeNull();
    });

    it('removes an adult only after a confirm that says what will happen', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(
            within(rowOf('Karim Uddin')).getByRole('button', {
                name: /Remove from group/,
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove Karim Uddin from the group?',
        });

        expect(dialog).toHaveTextContent(
            'Karim Uddin will no longer see or manage the dependants of this group.',
        );
        expect(dialog).toHaveTextContent('Their own records stay with them.');
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Remove from group' }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/family/g1/members/m2');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });

    it('says something else when a dependant is removed', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(
            within(rowOf('Nusrat Jahan')).getByRole('button', {
                name: /Remove from group/,
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove Nusrat Jahan from the group?',
        });

        expect(dialog).toHaveTextContent(
            'The record of Nusrat Jahan leaves this group and nobody here can open it.',
        );
        expect(dialog).toHaveTextContent(
            'You can bring them back from this page for a limited time.',
        );
    });

    it('shows the remove as busy and sends it once', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(
            within(rowOf('Karim Uddin')).getByRole('button', {
                name: /Remove from group/,
            }),
        );

        const confirm = within(screen.getByRole('alertdialog')).getByRole(
            'button',
            { name: 'Remove from group' },
        );

        await user.click(confirm);
        expect(confirm).toHaveAttribute('aria-busy', 'true');
        await user.click(confirm);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('asks for the second step when the server wants it, then removes', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(
            within(rowOf('Nusrat Jahan')).getByRole('button', {
                name: /Remove from group/,
            }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove from group',
            }),
        );

        const callbacks = visit.mock.calls[0]?.[1] as Callbacks;

        act(() => {
            callbacks.onSuccess?.(pageWith({ code: 'step_up_required' }));
            callbacks.onFinish?.();
        });

        const stepUpDialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });
        const field = stepUpDialog.querySelector('input');

        // The only one: the confirm under it is closed (an open one would be hidden, not gone).
        expect(
            screen.getAllByRole('alertdialog', { hidden: true }),
        ).toHaveLength(1);

        await user.type(field as HTMLInputElement, '482913');
        expect(post.mock.calls[0]?.[0]).toBe('/app/step-up');

        const stepUpCallbacks = post.mock.calls[0]?.[2] as Callbacks;

        act(() => {
            stepUpCallbacks.onSuccess?.(pageWith(null));
            stepUpCallbacks.onFinish?.();
        });

        expect(visit).toHaveBeenCalledTimes(2);
        expect(visit.mock.calls[1]?.[0]).toBe('/app/family/g1/members/m3');
        expect(visit.mock.calls[1]?.[1]).toMatchObject({ method: 'delete' });
    });

    it('hands the holder role over only after a confirm, with the member id', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(
            within(rowOf('Karim Uddin')).getByRole('button', {
                name: /Make holder/,
            }),
        );

        const dialog = screen.getByRole('alertdialog', {
            name: 'Make Karim Uddin the holder?',
        });

        expect(dialog).toHaveTextContent(
            'Karim Uddin will be the one who invites and removes adults.',
        );
        expect(dialog).toHaveTextContent('You stay in the group as an adult.');
        expect(post).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Make holder' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/family/g1/holder');
        expect(post.mock.calls[0]?.[1]).toEqual({ member_id: 'm2' });
    });

    // The notice to the new holder says the same (wp/08-a-fix3).
    it.each([
        [
            'en',
            /Make holder/,
            'Invitations to adults that are still waiting will end. Karim Uddin can send them again.',
        ],
        [
            'bn',
            /গ্রুপ প্রধান করুন/,
            'বড়দের যে আমন্ত্রণগুলো এখনও অপেক্ষায় আছে, সেগুলো শেষ হয়ে যাবে। Karim Uddin চাইলে আবার পাঠাতে পারবেন।',
        ],
    ] as const)(
        'says before the hand-over that waiting invitations end (%s)',
        async (locale, button, words) => {
            const user = userEvent.setup();
            renderKit(<Family {...props} />, { locale });

            await user.click(
                within(rowOf('Karim Uddin')).getByRole('button', {
                    name: button,
                }),
            );

            expect(screen.getByRole('alertdialog')).toHaveTextContent(words);
            expect(screen.getByRole('alertdialog')).not.toHaveTextContent(
                'প্রাপ্তবয়স্কদের',
            );
        },
    );

    it('leaves the group only after a confirm that says what ends', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(screen.getByRole('button', { name: 'Leave group' }));

        const dialog = screen.getByRole('alertdialog', {
            name: "Leave Rahima's family?",
        });

        expect(dialog).toHaveTextContent(
            'You will no longer see or manage the dependants of this group.',
        );
        expect(dialog).toHaveTextContent('Your own records stay with you.');
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(dialog).getByRole('button', { name: 'Leave group' }),
        );

        expect(visit.mock.calls[0]?.[0]).toBe('/app/family/g1/members/m1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });

    it('explains why the last adult cannot leave and offers no leave button', () => {
        renderKit(
            <Family
                {...props}
                groups={[
                    {
                        ...group,
                        lastAdultWithDependants: true,
                        actions: { ...group.actions, leave: null },
                    },
                ]}
            />,
        );

        expect(
            screen.getByText(
                'Nobody else in this family can look after the dependants now. Before you leave, add another adult or remove the dependants.',
            ),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Leave group' }),
        ).toBeNull();
    });

    it('lists a waiting invitation with the masked number and cancels it after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        const row = rowOf('********678');

        expect(within(row).getByText('Waiting')).toBeVisible();
        expect(within(row).getByText('Brother or sister')).toBeVisible();
        expect(within(row).getByText(/27\/12\/2026/)).toBeVisible();

        await user.click(
            within(row).getByRole('button', { name: /Cancel invitation/ }),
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

        expect(visit.mock.calls[0]?.[0]).toBe('/app/family/invitations/i1');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
    });

    it('lists a removed dependant with the last restore day and restores them', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        const row = rowOf('Sumaiya Akter');

        expect(within(row).getByText(/10\/12\/2026/)).toBeVisible();
        expect(within(row).getByText(/09\/01\/2027/)).toBeVisible();

        await user.click(
            within(row).getByRole('button', { name: /Restore member/ }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(
            '/app/family/g1/dependants/p9/restore',
        );
    });

    it('shows no waiting or removed list when there is none', () => {
        renderKit(
            <Family
                {...props}
                groups={[{ ...group, pendingInvitations: [], removed: [] }]}
            />,
        );

        expect(screen.queryByText('Waiting invitations')).toBeNull();
        expect(screen.queryByText('Removed members')).toBeNull();
    });

    it('before the first group: says so and offers the two ways to start', () => {
        renderKit(<Family {...empty} />);

        expect(screen.getByText('No family group yet')).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Add dependant' }),
        ).toHaveAttribute('href', '/app/family/dependants/new');
        expect(
            screen.getByRole('link', { name: 'Invite a family adult' }),
        ).toHaveAttribute('href', '/app/family/invite');
    });

    it('before the first group: a group can be made by name', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...empty} />);

        await user.click(
            screen.getByRole('button', { name: 'Create family group' }),
        );
        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText('This field is needed to continue.'),
        ).toBeVisible();

        await user.type(
            screen.getByRole('textbox', { name: /Group name/ }),
            'Begum family',
        );
        await user.click(
            screen.getByRole('button', { name: 'Create family group' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/family');
        expect(post.mock.calls[0]?.[1]).toEqual({ name: 'Begum family' });
    });

    it('shows the refusal of the group name from the server', () => {
        signedIn(
            { errors: { name: 'Use letters, spaces, dots, hyphens.' } },
            '/app/family',
        );
        renderKit(<Family {...empty} />);

        expect(
            screen.getByText('Use letters, spaces, dots, hyphens.'),
        ).toBeVisible();
        expect(
            screen.getByRole('textbox', { name: /Group name/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('shows a refusal of the whole action and the cool-off', () => {
        signedIn(
            {
                errors: {
                    form: 'You hold this family. Hand it to another adult first, then leave.',
                },
            },
            '/app/family',
        );
        renderKit(
            <Family
                {...props}
                problem={{ code: 'cooloff_active', minutes: 90 }}
            />,
        );

        const alerts = screen
            .getAllByRole('alert')
            .map((alert) => alert.textContent)
            .join(' ');

        expect(alerts).toContain(
            'You hold this family. Hand it to another adult first, then leave.',
        );
        expect(alerts).toContain(
            'Your PIN was reset recently. You can do this in 90 minutes.',
        );
    });

    it('an adult who is not the holder sees the members but no holder actions', () => {
        renderKit(
            <Family
                {...props}
                groups={[
                    {
                        ...group,
                        viewerRole: 'adult',
                        pendingInvitations: [],
                        members: group.members.map((row) => ({
                            ...row,
                            isMe: row.memberId === 'm2',
                            removeUrl: null,
                            makeHolderUrl: null,
                        })),
                        actions: {
                            leave: '/app/family/g1/members/m2',
                            addDependant: '/app/family/g1/dependants/new',
                            inviteAdult: null,
                        },
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('You are an adult of this group'),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: /Make holder/ }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: /Remove from group/ }),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Invite a family adult' }),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Leave group' }),
        ).toBeVisible();
    });
});
