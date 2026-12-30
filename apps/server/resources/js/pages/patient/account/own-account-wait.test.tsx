// The own-account move on the pages around it (plan-WP-08 decision 38; lead, 23 Dec 2026): the days in
// which another manager may object, the offer to stay on the invitations page, and on the data rights
// page the word to a holder that the family must be handed over before the account can be deleted.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp, tabs, useLooks } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import type {
    AccountConsentText,
    DataRightsPageProps,
    InvitationsPageProps,
    OwnAccountPageProps,
    ReceivedInvitationRow,
} from '@/types/accounts-pages';
import DataRights from './data-rights';
import Invitations from './invitations';
import OwnAccount from './own-account';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const form: OwnAccountPageProps = {
    person: { personId: 'p4', name: 'Farid' },
    ownAccountAge: 16,
    waitDays: 3,
    pending: null,
    stepUp,
    problem: null,
    actions: { start: '/app/people/p4/own-account', back: '/app/people/p4' },
};

const text = (
    key: 'signup_required' | 'signup_optional',
): AccountConsentText => ({
    key,
    version: 1,
    locale: 'bn',
    required: key === 'signup_required',
    title: key,
    body: ['Words.'],
    isDraft: false,
});

const row: ReceivedInvitationRow = {
    invitationId: 'i3',
    kind: 'own_account',
    expiresAt: '2027-01-25T04:00:00Z',
    acceptFrom: null,
    codeLength: null,
    documents: [text('signup_required'), text('signup_optional')],
    turnsOnTwoStep: false,
    acceptUrl: '/app/invitations/i3/accept',
    declineUrl: '/app/invitations/i3/decline',
};

const invitations: InvitationsPageProps = {
    invitations: [row],
    stay: null,
    actions: { back: '/app/family' },
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app');
});

describe('the page of the manager', () => {
    it('says before the start how many days the others have, and nothing when there are none', () => {
        const { unmount } = renderKit(<OwnAccount {...form} />);
        expect(screen.getByText(/can accept after 3 days/)).toBeVisible();
        unmount();

        renderKit(<OwnAccount {...form} waitDays={0} />);
        expect(screen.queryByText(/can accept after/)).toBeNull();
    });

    it('shows from which day a waiting move can be accepted', () => {
        renderKit(
            <OwnAccount
                {...form}
                pending={{
                    invitationId: 'i7',
                    phoneMasked: '*******678',
                    startedBy: 'Karim Ali',
                    startedAt: '2027-01-15T04:00:00Z',
                    acceptFrom: '2027-01-18T04:00:00Z',
                    expiresAt: '2027-01-25T04:00:00Z',
                    cancelUrl: '/app/people/p4/own-account/i7',
                }}
                actions={{ ...form.actions, start: null }}
            />,
        );

        expect(screen.getByText('Can be accepted from')).toBeVisible();
        expect(screen.queryByText(/can accept after/)).toBeNull();
    });
});

describe('the page of the young person', () => {
    it('holds the accept back until the day, and still lets them decline', () => {
        renderKit(
            <Invitations
                {...invitations}
                invitations={[{ ...row, acceptFrom: '2027-01-18T04:00:00Z' }]}
            />,
        );

        expect(screen.getByText(/You can accept from/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Accept' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Decline' })).toBeEnabled();
    });

    it('accepts without a code, with both texts and the language they were read in', async () => {
        const user = userEvent.setup();
        renderKit(<Invitations {...invitations} />);

        await user.click(
            screen.getByRole('checkbox', { name: /I agree.*\(required\)/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Accept' }));

        expect(post.mock.calls[0]?.[1]).toEqual({
            code: null,
            ticks: { signup_required: true, signup_optional: false },
            versions: { signup_required: 1, signup_optional: 1 },
            shownLocale: 'bn',
        });
    });

    it('offers to stay in the family as long as the offer is open', () => {
        renderKit(
            <Invitations
                {...invitations}
                invitations={[]}
                stay={{
                    familyName: 'Family of Karim',
                    until: '2027-01-22T04:00:00Z',
                    url: '/app/family/stay',
                }}
            />,
        );

        expect(
            screen.getByText('Do you want to stay in "Family of Karim"?'),
        ).toBeVisible();
        expect(screen.getByRole('link', { name: 'Choose' })).toHaveAttribute(
            'href',
            '/app/family/stay',
        );
        expect(
            screen.queryByText('No invitation is waiting for you'),
        ).toBeNull();
    });
});

describe('the data rights page of a holder', () => {
    const page = (handOverFirst: boolean): DataRightsPageProps => ({
        tabs,
        people: [
            {
                personId: 'p1',
                name: 'Rahima Begum',
                removed: false,
                requestUrl: '/app/people/p1/data-requests',
                soleManagerOf: [],
                handOverFirst,
            },
        ],
        deletionWaitDays: 30,
        selectedPersonId: null,
        requests: {
            data: [],
            meta: { next_cursor: null, prev_cursor: null, per_page: 20 },
            links: { next: null, prev: null },
        } as unknown as DataRightsPageProps['requests'],
        exportLinkHours: 24,
        exportMaxDownloads: 3,
        stepUp,
        problem: null,
    });

    it('says that a complaint is open, and lets the deletion be asked for', () => {
        const props = page(false);
        const { unmount } = renderKit(<DataRights {...props} />);
        expect(screen.queryByText(/open complaint/)).toBeNull();
        unmount();

        const people = [
            {
                ...props.people[0]!,
                deletionWarnings: ['open_complaint' as const],
            },
        ];
        renderKit(<DataRights {...props} people={people} />);
        expect(
            screen.getByText(/You have an open complaint with us/),
        ).toBeVisible();
        expect(
            screen.getByRole('button', { name: /Ask to delete my account/ }),
        ).toBeEnabled();
    });

    it('says before the asking that the family must be handed over first', () => {
        const { unmount } = renderKit(<DataRights {...page(true)} />);
        expect(
            screen.getByText(/Hand the family to another adult first/),
        ).toBeVisible();
        unmount();

        renderKit(<DataRights {...page(false)} />);
        expect(screen.queryByText(/Hand the family/)).toBeNull();
    });
});
