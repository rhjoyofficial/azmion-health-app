// A refusal must look like one (plan-WP-08 decision 46). The cool-off after a PIN reset comes back
// as a normal page (303) with the problem flashed, which the Inertia client calls a success: the
// page must not say "received" or empty the form then. And a refused removal closes its confirm, so
// the words of the refusal at the top of the page can be read.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn, stepUp, tabs } from '@/kit/accounts/test-support';
import { renderKit } from '@/kit/test/render';
import type {
    CaregiverLinkPageProps,
    CaregiversPageProps,
    DataRightsPageProps,
    InviteAdultPageProps,
    SharingPageProps,
} from '@/types/accounts-pages';
import CaregiverLink from './caregiver-link';
import Caregivers from './caregivers';
import DataRights from './data-rights';
import InviteAdult from './invite-adult';
import Sharing from './sharing';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

type Callbacks = {
    onSuccess?: (page: Page) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const coolingOff = {
    props: { errors: {}, problem: { code: 'cooloff_active', minutes: 90 } },
} as unknown as Page;

/** The server's answer to the last write: the cool-off, as the page problem. */
function answerCoolOff(callbacks: Callbacks) {
    act(() => {
        callbacks.onSuccess?.(coolingOff);
        callbacks.onFinish?.();
    });
}

/** The server's answer to the last write: a refusal of the whole form. */
function answerRefused(callbacks: Callbacks) {
    act(() => {
        callbacks.onError?.({ form: 'This link has ended.' });
        callbacks.onFinish?.();
    });
}

const lastPost = () => (post.mock.calls.at(-1)?.[2] ?? {}) as Callbacks;
const lastVisit = () => (visit.mock.calls.at(-1)?.[1] ?? {}) as Callbacks;
const inDialog = (name: string) =>
    within(screen.getByRole('alertdialog')).getByRole('button', { name });

const rahima = { personId: 'p1', name: 'Rahima Begum' };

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
        data: [],
        meta: { page: 1, limit: 20, total: 40, last_page: 2 },
        links: {},
    },
    exportLinkHours: 24,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

const link: CaregiverLinkPageProps = {
    person: rahima,
    link: {
        linkId: 'l1',
        caregiverName: 'Karim Uddin',
        scopes: ['bookings'],
        validUntil: null,
        acceptedAt: '2026-12-01T06:00:00Z',
    },
    scopesOffered: ['bookings'],
    endPresetsDays: [30],
    document: null,
    issuedCode: null,
    stepUp,
    problem: null,
    actions: {
        submit: '/app/caregiver-links/l1',
        remove: '/app/caregiver-links/l1',
        back: '/app/caregivers',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe('the cool-off is not a success', () => {
    it('my data rights never says "Request received" for a request the server refused', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRights} />);

        await user.click(
            screen.getByRole('button', { name: 'Prepare my data' }),
        );
        await user.click(inDialog('Prepare my data'));
        answerCoolOff(lastPost());

        expect(screen.queryByText('Request received')).toBeNull();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('inviting an adult keeps the typed number, because nothing was sent', async () => {
        const user = userEvent.setup();
        const props: InviteAdultPageProps = {
            group: null,
            pending: [],
            issuedCode: null,
            stepUp,
            problem: null,
            actions: { submit: '/app/family/invitations', back: '/app/family' },
        };

        renderKit(<InviteAdult {...props} />);

        const number = () =>
            screen.getByRole('textbox', { name: /mobile number/i });

        await user.type(number(), '01712345678');

        const typed = (number() as HTMLInputElement).value;

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        await user.click(inDialog('Send invitation'));
        answerCoolOff(lastPost());

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(number()).toHaveValue(typed);
    });

    // The corrected case: the phone box groups its digits when it loses the focus.
    it('inviting an adult keeps the typed number as the box shows it, because nothing was sent', async () => {
        const user = userEvent.setup();
        const props: InviteAdultPageProps = {
            group: null,
            pending: [],
            issuedCode: null,
            stepUp,
            problem: null,
            actions: { submit: '/app/family/invitations', back: '/app/family' },
        };

        renderKit(<InviteAdult {...props} />);

        const number = () =>
            screen.getByRole('textbox', { name: /mobile number/i });

        await user.type(number(), '01712345678');
        await user.tab();
        await user.click(screen.getByRole('button', { name: 'Continue' }));
        await user.click(inDialog('Send invitation'));
        answerCoolOff(lastPost());

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(number()).toHaveValue('1712-345678');
    });

    it('sharing keeps the ticks that were not saved', async () => {
        const user = userEvent.setup();
        const props: SharingPageProps = {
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

        renderKit(<Sharing {...props} />);

        const tick = () =>
            screen.getByRole('checkbox', { name: 'Book consults' });

        await user.click(tick());
        await user.click(screen.getByRole('button', { name: 'Save sharing' }));
        await user.click(inDialog('Yes, share'));
        expect(visit).toHaveBeenCalledTimes(1);
        act(() => {
            lastVisit().onSuccess?.({
                props: { ...props, ...coolingOff.props },
            } as unknown as Page);
            lastVisit().onFinish?.();
        });

        expect(tick()).toBeChecked();
    });
});

describe('a refused removal closes its confirm', () => {
    it('on the caregivers page', async () => {
        const user = userEvent.setup();
        const props: CaregiversPageProps = {
            tabs,
            given: [
                {
                    linkId: 'l1',
                    person: rahima,
                    caregiverName: 'Karim Uddin',
                    scopes: ['bookings'],
                    validUntil: null,
                    acceptedAt: '2026-12-01T06:00:00Z',
                    url: '/app/caregiver-links/l1',
                    removeUrl: '/app/caregiver-links/l1',
                },
            ],
            pending: [],
            caringFor: [],
            people: [],
        };

        renderKit(<Caregivers {...props} />);
        await user.click(screen.getByRole('button', { name: 'Remove link' }));
        await user.click(inDialog('Remove link'));
        expect(visit).toHaveBeenCalledTimes(1);
        answerRefused(lastVisit());

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('on the page of one link', async () => {
        const user = userEvent.setup();
        renderKit(<CaregiverLink {...link} />);

        await user.click(screen.getByRole('button', { name: 'Remove link' }));
        await user.click(inDialog('Remove link'));
        expect(visit).toHaveBeenCalledTimes(1);
        answerRefused(lastVisit());

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('for "Show again" on the sharing page', async () => {
        const user = userEvent.setup();
        renderKit(
            <Sharing
                tabs={tabs}
                person={rahima}
                version="v7"
                grantees={[]}
                caregivers={[]}
                hidden={[
                    {
                        ruleId: 'h1',
                        itemType: 'prescription',
                        itemId: 'rx1',
                        hiddenFrom: null,
                        hiddenAt: '2026-12-05T06:00:00Z',
                        unhideUrl: '/app/people/p1/hidden/h1',
                    },
                ]}
                stepUp={stepUp}
                problem={null}
                actions={{
                    save: '/app/people/p1/sharing',
                    back: '/app/account',
                }}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Show again' }));
        await user.click(inDialog('Show again'));
        expect(visit).toHaveBeenCalledTimes(1);
        answerRefused(lastVisit());

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('my data rights: the list that did not load', () => {
    it('says so and offers to try again', async () => {
        const user = userEvent.setup();
        renderKit(
            <DataRights
                {...dataRights}
                requests={{
                    ...dataRights.requests,
                    data: [
                        {
                            requestId: 'r1',
                            person: rahima,
                            type: 'correction',
                            status: 'received',
                            origin: 'request',
                            createdAt: '2026-12-10T04:00:00Z',
                            dueAt: '2027-01-09T04:00:00Z',
                            closedAt: null,
                            outcome: null,
                            export: null,
                            cancelUrl: null,
                            downloadUrl: null,
                        },
                    ],
                }}
            />,
        );

        await user.click(screen.getByRole('button', { name: /next page/i }));

        const callbacks = get.mock.calls[0]?.[2] as {
            onNetworkError?: () => false;
            onFinish?: () => void;
        };

        act(() => {
            callbacks.onNetworkError?.();
            callbacks.onFinish?.();
        });

        expect(
            screen.getByRole('button', { name: /try again/i }),
        ).toBeVisible();
    });
});
