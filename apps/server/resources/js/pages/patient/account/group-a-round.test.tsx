// What the security round of group A changed for the screens (merge of a3561d9):
// - an empty NID box never removes a NID; "Remove NID" is its own button, with its own confirm, and
//   sends `remove_nid: true` alone, so nothing else is written with it;
// - removing a dependant may say why, from the fixed list only; an adult is removed without a reason;
// - a refusal that belongs to no field (a health list that is full, say) stands at the top of the
//   page: on a phone the reader is far below it, so the page brings the words into view.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { AccountPage, usePlainRun } from '@/kit/accounts/account-page';
import { AllergyList } from '@/kit/accounts/health-lists';
import { IdentityCard } from '@/kit/accounts/identity-card';
import { signedIn, stepUp, tabs } from '@/kit/test/accounts';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { renderKit } from '@/kit/test/render';
import type { FamilyMemberRow, FamilyPageProps } from '@/types/accounts-pages';
import Family from './family';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Sent = {
    method?: string;
    data?: unknown;
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
};

const sent = (index = 0) => visit.mock.calls[index]![1] as Sent;

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('remove a saved NID', () => {
    function Card({
        nidMasked = '*********4321' as string | null,
        saveUrl = '/app/account/identity' as string | null,
    }) {
        return (
            <main>
                <IdentityCard
                    nidMasked={nidMasked}
                    address="House 12, Amtali"
                    showUrl={null}
                    saveUrl={saveUrl}
                    run={usePlainRun()}
                />
            </main>
        );
    }

    it('asks first, says what will happen, and sends remove_nid alone', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Remove NID' }));

        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove the saved NID?',
        });

        expect(dialog).toHaveTextContent(
            'The NID is deleted from this profile. The address stays. You can add an NID again later.',
        );
        expect(visit).not.toHaveBeenCalled();
        await expectNoAxeViolations(dialog);

        await user.click(
            within(dialog).getByRole('button', { name: 'Remove NID' }),
        );

        expect(visit.mock.calls[0]![0]).toBe('/app/account/identity');
        expect(sent().method).toBe('put');
        expect(sent().data).toEqual({ remove_nid: true });

        act(() => sent().onSuccess?.({ props: {} } as unknown as Page));
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('closes its confirm when the server refuses', async () => {
        const user = userEvent.setup();
        renderKit(<Card />);

        await user.click(screen.getByRole('button', { name: 'Remove NID' }));
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove NID',
            }),
        );
        act(() => sent().onError?.({ form: 'Nothing was saved.' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('is not offered without a saved NID, nor to a reader', () => {
        const view = renderKit(<Card nidMasked={null} />);

        expect(screen.queryByRole('button', { name: 'Remove NID' })).toBeNull();

        view.rerender(<Card saveUrl={null} />);

        expect(screen.queryByRole('button', { name: 'Remove NID' })).toBeNull();
    });
});

describe('why a dependant is removed', () => {
    const row = (over: Partial<FamilyMemberRow>): FamilyMemberRow => ({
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
    });

    const props: FamilyPageProps = {
        tabs,
        groups: [
            {
                groupId: 'g1',
                name: "Rahima's family",
                viewerRole: 'holder',
                canManageDependants: true,
                maxMembers: 6,
                memberCount: 4,
                members: [
                    row({}),
                    row({
                        memberId: 'm2',
                        personId: 'p2',
                        name: 'Karim Uddin',
                        role: 'adult',
                        isMe: false,
                        url: null,
                        removeUrl: '/app/family/g1/members/m2',
                    }),
                    row({
                        memberId: 'm3',
                        personId: 'p3',
                        name: 'Nusrat Jahan',
                        role: 'dependant',
                        isMe: false,
                        url: '/app/people/p3',
                        removeUrl: '/app/family/g1/dependants/p3',
                    }),
                    row({
                        memberId: 'm4',
                        personId: 'p4',
                        name: 'Farid Ahmed',
                        role: 'dependant',
                        isMe: false,
                        url: '/app/people/p4',
                        removeUrl: '/app/family/g1/dependants/p4',
                    }),
                ],
                pendingInvitations: [],
                removed: [],
                lastAdultWithDependants: false,
                actions: { leave: null, addDependant: null, inviteAdult: null },
            },
        ],
        stepUp,
        problem: null,
        actions: {
            create: '/app/family',
            addDependant: null,
            inviteAdult: null,
            invitations: '/app/invitations',
        },
    };

    async function ask(user: ReturnType<typeof userEvent.setup>, name: string) {
        await user.click(
            within(screen.getByText(name).closest('li')!).getByRole('button', {
                name: /Remove from group/,
            }),
        );

        return screen.getByRole('alertdialog');
    }

    const confirm = (dialog: HTMLElement) =>
        within(dialog).getByRole('button', { name: 'Remove from group' });

    it('offers the fixed reasons and sends the one chosen', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        const dialog = await ask(user, 'Nusrat Jahan');

        expect(
            within(dialog)
                .getAllByRole('radio')
                .map((radio) => (radio as HTMLInputElement).value),
        ).toEqual(['added_by_mistake', 'no_longer_managed', 'other']);
        await expectNoAxeViolations(dialog);

        await user.click(
            within(dialog).getByRole('radio', { name: 'Added by mistake' }),
        );
        await user.click(confirm(dialog));

        expect(visit.mock.calls[0]![0]).toBe('/app/family/g1/dependants/p3');
        expect(sent().method).toBe('delete');
        expect(sent().data).toEqual({ reason: 'added_by_mistake' });
    });

    it('sends no reason when none is chosen', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        await user.click(confirm(await ask(user, 'Nusrat Jahan')));

        expect(sent().data).toEqual({});
    });

    it('never carries the reason of one person to the next', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        const first = await ask(user, 'Nusrat Jahan');

        await user.click(
            within(first).getByRole('radio', { name: 'Another reason' }),
        );
        await user.click(
            within(first).getByRole('button', { name: 'Go back' }),
        );
        await user.click(confirm(await ask(user, 'Farid Ahmed')));

        expect(sent().data).toEqual({});
    });

    it('asks no reason for an adult', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...props} />);

        const dialog = await ask(user, 'Karim Uddin');

        expect(within(dialog).queryAllByRole('radio')).toHaveLength(0);
    });
});

describe('a refusal of no field', () => {
    const scroll = vi.fn();
    // jsdom has no scrollIntoView of its own.
    const before = Object.getOwnPropertyDescriptor(
        Element.prototype,
        'scrollIntoView',
    );

    beforeEach(() => {
        Element.prototype.scrollIntoView = function (this: Element) {
            scroll(this.textContent);
        };
    });

    afterEach(() => {
        if (before) {
            Object.defineProperty(Element.prototype, 'scrollIntoView', before);
        } else {
            Reflect.deleteProperty(Element.prototype, 'scrollIntoView');
        }
    });

    function Full() {
        return (
            <AccountPage title="My profile" problem={null}>
                <AllergyList
                    rows={[]}
                    addUrl="/app/people/p1/allergies"
                    run={usePlainRun()}
                />
            </AccountPage>
        );
    }

    it('a full health list: the words of the server come into view, what was typed stays', async () => {
        const words =
            'This list is full. Remove a row before you add a new one.';
        const user = userEvent.setup();
        const view = renderKit(<Full />);

        await user.click(screen.getByRole('button', { name: 'Add allergy' }));
        await user.type(
            screen.getByRole('textbox', { name: /What causes it/ }),
            'Penicillin',
        );
        expect(scroll).not.toHaveBeenCalled();

        signedIn({ errors: { form: words } });
        view.rerender(<Full />);

        expect(screen.getByText(words)).toBeVisible();
        expect(scroll).toHaveBeenCalledTimes(1);
        expect(scroll.mock.calls[0]![0]).toContain(words);
        expect(
            screen.getByRole('textbox', { name: /What causes it/ }),
        ).toHaveValue('Penicillin');
    });

    // The corrected case: `Full` has no props, so its second render is the memoised first one and
    // never reads the new page props. Here the page element itself is new.
    it('a full health list, page rendered anew: the words of the server come into view, what was typed stays', async () => {
        const words =
            'This list is full. Remove a row before you add a new one.';
        const run = vi.fn();
        const page = () => (
            <AccountPage title="My profile" problem={null}>
                <AllergyList
                    rows={[]}
                    addUrl="/app/people/p1/allergies"
                    run={run}
                />
            </AccountPage>
        );
        const user = userEvent.setup();
        const view = renderKit(page());

        await user.click(screen.getByRole('button', { name: 'Add allergy' }));
        await user.type(
            screen.getByRole('textbox', { name: /What causes it/ }),
            'Penicillin',
        );
        expect(scroll).not.toHaveBeenCalled();

        signedIn({ errors: { form: words } });
        view.rerender(page());

        expect(screen.getByText(words)).toBeVisible();
        expect(scroll).toHaveBeenCalledTimes(1);
        expect(scroll.mock.calls[0]![0]).toContain(words);
        expect(
            screen.getByRole('textbox', { name: /What causes it/ }),
        ).toHaveValue('Penicillin');
    });

    it('a page without a refusal never moves', () => {
        renderKit(<Full />);

        expect(scroll).not.toHaveBeenCalled();
    });
});
