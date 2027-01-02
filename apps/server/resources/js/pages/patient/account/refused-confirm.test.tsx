// The server refuses a write that was confirmed in a dialog (plan-WP-08 decision 46: "the screen
// says"): the words of the refusal stand on the page, so the confirm must close, on every page that
// has one. A confirm left open covers those words, and on a phone it looks as if nothing happened.
// (caregivers, the page of one link, "Show again" and "Remove NID" are in refusals.test.tsx and
// group-a-round.test.tsx.)
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp, tabs } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import type {
    CaregiverLinkPageProps,
    ConsentsPageProps,
    DataRightsPageProps,
    FamilyPageProps,
    InvitationsPageProps,
    InviteAdultPageProps,
    OwnAccountPageProps,
    SharingPageProps,
} from '@/types/accounts-pages';
import CaregiverLink from './caregiver-link';
import Consents from './consents';
import DataRights from './data-rights';
import Family from './family';
import Invitations from './invitations';
import InviteAdult from './invite-adult';
import OwnAccount from './own-account';
import Sharing from './sharing';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Callbacks = {
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

type User = ReturnType<typeof userEvent.setup>;

const rahima = { personId: 'p1', name: 'Rahima Begum' };
const nusrat = { personId: 'p2', name: 'Nusrat Jahan' };
const none = {
    data: [],
    meta: { page: 1, limit: 20, total: 0, last_page: 1 },
    links: {},
};

const press = async (user: User, name: string | RegExp) =>
    user.click(screen.getByRole('button', { name }));

/** Presses the confirm of the open dialog; the server refuses the write it sent. */
async function confirmAndRefuse(user: User, name: string) {
    await user.click(
        within(screen.getByRole('alertdialog')).getByRole('button', { name }),
    );
    expect(post.mock.calls.length + visit.mock.calls.length).toBe(1);

    const callbacks = (post.mock.calls[0]?.[2] ??
        visit.mock.calls[0]?.[1] ??
        {}) as Callbacks;

    act(() => {
        callbacks.onError?.({ form: 'Refused.' });
        callbacks.onFinish?.();
    });
}

const family: FamilyPageProps = {
    tabs,
    groups: [
        {
            groupId: 'g1',
            name: "Rahima's family",
            viewerRole: 'holder',
            canManageDependants: true,
            maxMembers: 6,
            memberCount: 1,
            members: [
                {
                    memberId: 'm2',
                    ...nusrat,
                    role: 'dependant',
                    relationship: 'daughter',
                    joinedAt: '2026-11-01T04:00:00Z',
                    isMe: false,
                    consentNeeded: false,
                    ownAccountOffered: false,
                    url: '/app/people/p2',
                    consentUrl: null,
                    removeUrl: '/app/family/g1/dependants/p2',
                    makeHolderUrl: null,
                },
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

const invite: InviteAdultPageProps = {
    grownDependants: [],
    group: null,
    pending: [
        {
            invitationId: 'i1',
            phoneMasked: '********678',
            relationship: null,
            sentAt: '2026-12-20T04:00:00Z',
            expiresAt: '2026-12-27T04:00:00Z',
            cancelUrl: '/app/family/invitations/i1',
        },
    ],
    issuedCode: null,
    stepUp,
    problem: null,
    actions: { submit: '/app/family/invitations', back: '/app/family' },
};

const ownAccount: OwnAccountPageProps = {
    person: nusrat,
    ownAccountAge: 18,
    waitDays: 0,
    pending: null,
    stepUp,
    problem: null,
    actions: { start: '/app/people/p2/own-account', back: '/app/people/p2' },
};

const moveWaits: OwnAccountPageProps = {
    ...ownAccount,
    pending: {
        invitationId: 'i7',
        phoneMasked: '********432',
        startedBy: 'Karim Uddin',
        startedAt: '2026-12-20T04:00:00Z',
        acceptFrom: null,
        expiresAt: '2026-12-27T04:00:00Z',
        cancelUrl: '/app/people/p2/own-account/i7',
    },
    actions: { ...ownAccount.actions, start: null },
};

const dataRights: DataRightsPageProps = {
    tabs,
    people: [
        {
            ...rahima,
            removed: false,
            requestUrl: '/app/people/p1/data-requests',
        },
    ],
    requests: {
        ...none,
        data: [
            {
                requestId: 'r2',
                person: rahima,
                type: 'deletion',
                status: 'in_progress',
                origin: 'request',
                createdAt: '2026-12-10T04:00:00Z',
                dueAt: '2027-01-09T04:00:00Z',
                closedAt: null,
                outcome: null,
                export: null,
                cancelUrl: '/app/data-requests/r2/cancel',
                downloadUrl: null,
            },
        ],
    },
    exportLinkHours: 24,
    selectedPersonId: null,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

const consents: ConsentsPageProps = {
    tabs,
    person: rahima,
    people: [{ ...rahima, url: '/app/people/p1/consents' }],
    records: none,
    aiListening: true,
    requiredGiven: true,
    optionalGiven: true,
    neverGiven: { required: false, optional: false },
    stepUp,
    problem: null,
    actions: {
        aiListening: '/app/people/p1/ai-listening',
        withdrawOptional: '/app/people/p1/consents/withdraw-optional',
        withdrawRequired: '/app/people/p1/consents/withdraw-required',
        agree: null,
        agreeOptional: null,
        dataRights: '/app/account/data-rights',
    },
};

const sharing: SharingPageProps = {
    tabs,
    person: rahima,
    version: 'v7',
    grantees: [{ userId: 'u2', name: 'Karim Uddin', scopes: [] }],
    caregivers: [],
    hidden: [],
    stepUp,
    problem: null,
    actions: { save: '/app/people/p1/sharing', back: '/app/account' },
};

const newLink: CaregiverLinkPageProps = {
    person: rahima,
    link: null,
    scopesOffered: ['bookings'],
    endPresetsDays: [30],
    document: null,
    issuedCode: null,
    stepUp,
    problem: null,
    actions: {
        submit: '/app/people/p1/caregivers',
        remove: null,
        back: '/app/caregivers',
    },
};

const invitations: InvitationsPageProps = {
    stay: null,
    invitations: [
        {
            invitationId: 'i2',
            kind: 'caregiver',
            expiresAt: '2026-12-28T04:00:00Z',
            acceptFrom: null,
            codeLength: 6,
            documents: [],
            turnsOnTwoStep: true,
            acceptUrl: '/app/invitations/i2/accept',
            declineUrl: '/app/invitations/i2/decline',
        },
    ],
    actions: { back: '/app/family' },
};

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('a refused write closes its confirm', () => {
    it('removing a member of the family group', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...family} />);

        await press(user, /Remove from group/);
        await confirmAndRefuse(user, 'Remove from group');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('inviting an adult: the number stays, and can be sent again', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...invite} />);

        await user.type(
            screen.getByRole('textbox', { name: /Their mobile number/ }),
            '01712345678',
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /Who they are to you/ }),
            'sibling',
        );
        await press(user, 'Continue');
        await confirmAndRefuse(user, 'Send invitation');

        expect(screen.queryByRole('alertdialog')).toBeNull();

        await press(user, 'Continue');

        expect(
            screen.getByRole('alertdialog', {
                name: 'Is this the right number? +880 1712-345678',
            }),
        ).toBeVisible();
    });

    it('cancelling an invitation of an adult', async () => {
        const user = userEvent.setup();
        renderKit(<InviteAdult {...invite} />);

        await press(user, /Cancel invitation/);
        await confirmAndRefuse(user, 'Cancel invitation');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('starting the move to an own account', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...ownAccount} />);

        await user.type(
            screen.getByRole('textbox', { name: /Their own mobile number/ }),
            '01812345678',
        );
        await press(user, 'Continue');
        await confirmAndRefuse(user, 'Start the move');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('cancelling the move to an own account', async () => {
        const user = userEvent.setup();
        renderKit(<OwnAccount {...moveWaits} />);

        await press(user, 'Cancel the move');
        await confirmAndRefuse(user, 'Cancel the move');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('asking for a copy of the data, and cancelling a request', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRights} />);

        await press(user, 'Prepare my data');
        await confirmAndRefuse(user, 'Prepare my data');
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.queryByText('We have received your request')).toBeNull();

        post.mockClear();
        await press(user, 'Cancel request');
        await confirmAndRefuse(user, 'Cancel request');
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('withdrawing AI listening', async () => {
        const user = userEvent.setup();
        renderKit(<Consents {...consents} />);

        await user.click(screen.getByRole('switch', { name: 'AI listening' }));
        await confirmAndRefuse(user, 'Withdraw AI listening');

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('switch', { name: 'AI listening' }),
        ).toBeChecked();
    });

    it('sharing more', async () => {
        const user = userEvent.setup();
        renderKit(<Sharing {...sharing} />);

        await user.click(
            screen.getByRole('checkbox', {
                name: 'See my consults',
            }),
        );
        await press(user, 'Save sharing');
        await confirmAndRefuse(user, 'Yes, share');

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByRole('checkbox', {
                name: 'See my consults',
            }),
        ).toBeChecked();
    });

    it('inviting a caregiver', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...newLink} />);

        await user.type(
            screen.getByRole('textbox', { name: /Caregiver's mobile number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('radio', { name: 'No end date' }));
        await press(user, 'Send invitation');
        await confirmAndRefuse(user, 'Send invitation');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('declining an invitation', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...invitations} />);

        await press(user, 'Decline');
        await confirmAndRefuse(user, 'Decline');

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});
