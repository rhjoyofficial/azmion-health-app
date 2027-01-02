// AD-23 the accept of a deletion and its undo (plan-WP-08 decision 33, CR-28). Accepting switches the
// account off at once and deletes nothing: the page says so, says who can change their mind, and
// asks for the last 3 digits of the masked phone, or, for a request that operations opened, for the
// last 4 characters of the request id. A refusal is the message with one line per reason. While it
// is switched off the page shows the accept, the last day, the last notice and why the end is
// stopped, and an admin can undo the accept with a reason. The queue and the look-up name the state.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    REQUEST_URL,
    correctionRequest,
    foundAccount,
    lookupPage,
} from '@/kit/test/accounts-admin';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    DataRequestPageProps,
    DataRequestsPageProps,
} from '@/types/admin-pages';
import AccountLookup from '../accounts/lookup';
import DataRequests from './index';
import DataRequest from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);

const ACCEPT = `${REQUEST_URL}/accept-deletion`;
const UNDO = `${REQUEST_URL}/undo-accept`;
const AGAIN = `${REQUEST_URL}/notice-again`;
const ID = '019b3f6e-0000-7000-8000-0000000091ad';

const asked: DataRequestPageProps = {
    ...correctionRequest,
    correction: null,
    request: {
        ...correctionRequest.request,
        requestId: ID,
        type: 'deletion',
        details: null,
        switchedOff: null,
    },
    actions: {
        ...correctionRequest.actions,
        acceptDeletion: ACCEPT,
        undoAccept: null,
    },
};

const byOperations: DataRequestPageProps = {
    ...asked,
    request: { ...asked.request, origin: 'operations' },
};

/** The state word joins the type at the merge. */
const off: DataRequestPageProps = {
    ...asked,
    request: {
        ...asked.request,
        status: 'switched_off' as never,
        switchedOff: {
            acceptedAt: '2026-12-22T10:00:00+06:00',
            eraseAfter: '2027-02-20T10:00:00+06:00',
            lastNoticeAt: null,
            stopped: null,
        },
    },
    nextStatuses: [],
    actions: {
        ...asked.actions,
        update: null,
        assignToMe: null,
        acceptDeletion: null,
        undoAccept: UNDO,
    },
};

const stopped: DataRequestPageProps = {
    ...off,
    request: {
        ...off.request,
        switchedOff: {
            acceptedAt: '2026-12-22T10:00:00+06:00',
            eraseAfter: '2027-02-20T10:00:00+06:00',
            lastNoticeAt: '2027-02-13T09:00:00+06:00',
            stopped: {
                at: '2027-02-20T11:00:00+06:00',
                reason: 'A legal hold is on this person. Nothing can be deleted until it is released.',
            },
        },
    },
};

function onPage(errors: Record<string, unknown> = {}) {
    setAdminPage(REQUEST_URL, {
        permissions: ['accounts.data_rights.process'],
        extra: { errors },
    });
}

/** The card with this heading (an AdminCard is a section without a name of its own). */
function cardOf(name: string): HTMLElement {
    const card = screen
        .getByRole('heading', { level: 2, name })
        .closest('section');

    if (card === null) {
        throw new Error(`No card with the heading ${name}`);
    }

    return card;
}

const acceptButton = () =>
    screen.getByRole('button', { name: 'Accept and switch off' });

beforeEach(() => {
    vi.clearAllMocks();
    onPage();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the deletion of an account, %s',
    (_name, look) => {
        it.each([
            ['to accept', asked],
            ['opened by operations', byOperations],
            ['switched off', off],
            ['stopped', stopped],
        ] as const)('has no axe violation, %s', async (_state, given) => {
            applyTheme(look.theme);
            const { container } = renderKit(<DataRequest {...given} />, {
                locale: look.locale,
            });

            await expectNoAxeViolations(container);
        });
    },
);

describe('accepting a deletion', () => {
    it('says that it switches off now and deletes nothing today', () => {
        renderKit(<DataRequest {...asked} />);
        const card = cardOf('Accept the deletion for Rafi Ahmed');

        expect(card).toHaveTextContent(
            'Rafi Ahmed is switched off at once: no sign-in, and nobody the record was shared with can open it.',
        );
        expect(card).toHaveTextContent(
            'Nothing is deleted today. The person, or a parent of a child, can keep the account until the last day, and is told that day. After it the profile and the health data the person gave us are deleted for good.',
        );
        expect(card).toHaveTextContent(
            'What a doctor or a lab wrote, such as consults and signed prescriptions, and receipts, payments and consents stay locked for the years they have to be kept. The account behind them then has no name and no phone; only the paper of a signed prescription still shows the name.',
        );
        expect(screen.queryByText(/cannot be undone/)).toBeNull();
        expect(screen.queryByText(/Run the deletion/)).toBeNull();
    });

    it('needs the last 3 digits of the masked phone before its button works', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...asked} />);

        expect(acceptButton()).toBeDisabled();

        const field = screen.getByRole('textbox', {
            name: /^Last 3 digits of the phone \*{7}678/,
        });

        await user.type(field, '67');
        expect(acceptButton()).toBeDisabled();

        await user.type(field, '9');
        await user.click(acceptButton());

        expect(post).not.toHaveBeenCalled();
        expect(field).toHaveAccessibleDescription(
            /These are not the last 3 digits of \*{7}678\./,
        );
    });

    it('sends the typed digits, in a POST body', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...asked} />);

        await user.type(
            screen.getByRole('textbox', { name: /^Last 3 digits/ }),
            '678',
        );
        await user.click(acceptButton());

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            ACCEPT,
            { typed: '678' },
            expect.any(Object),
        );
    });

    it('opened by operations: the last 4 characters of the request id, which the page shows', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...byOperations} />);

        expect(screen.queryByRole('textbox', { name: /^Last 3/ })).toBeNull();
        expect(screen.getByText(new RegExp(ID))).toBeVisible();

        const field = screen.getByRole('textbox', {
            name: /^Last 4 characters of the request ID/,
        });

        await user.type(field, '91a');
        expect(acceptButton()).toBeDisabled();

        await user.clear(field);
        await user.type(field, '0000');
        await user.click(acceptButton());
        expect(post).not.toHaveBeenCalled();
        expect(field).toHaveAccessibleDescription(
            /These are not the last 4 characters of the request ID\./,
        );

        await user.clear(field);
        await user.type(field, '91AD');
        await user.click(acceptButton());
        expect(post).toHaveBeenCalledWith(
            ACCEPT,
            { typed: '91ad' },
            expect.any(Object),
        );
    });

    it.each([
        [
            'lines of one text',
            'This account cannot be switched off yet.\nA legal hold is on this person.\nWallet balance',
        ],
        [
            'a list',
            [
                'This account cannot be switched off yet.',
                'A legal hold is on this person.',
                'Wallet balance',
            ],
        ],
    ])(
        'a refusal is the message, then one line per reason, as %s',
        (_kind, acceptDeletion) => {
            onPage({ acceptDeletion });
            renderKit(<DataRequest {...asked} />);
            const alert = screen.getByRole('alert');

            expect(
                within(alert).getByText(
                    'This account cannot be switched off yet.',
                ),
            ).toBeVisible();
            expect(
                within(alert)
                    .getAllByRole('listitem')
                    .map((item) => item.textContent),
            ).toEqual(['A legal hold is on this person.', 'Wallet balance']);
        },
    );

    it('what the server says about the typed text stands at the field', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...asked} />);
        const field = screen.getByRole('textbox', { name: /^Last 3 digits/ });

        await user.type(field, '678');
        await user.click(acceptButton());

        const options = post.mock.calls[0]?.[2] as {
            onError?: (errors: Record<string, string>) => void;
            onFinish?: () => void;
        };

        act(() => {
            options.onError?.({ typed: 'Type the last 3 digits again.' });
            options.onFinish?.();
        });

        expect(field).toHaveAccessibleDescription(
            /Type the last 3 digits again\./,
        );
    });

    it('a reader who may not accept gets no card', () => {
        renderKit(
            <DataRequest
                {...asked}
                actions={{ ...asked.actions, acceptDeletion: null }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Accept and switch off' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Undo the accept' }),
        ).toBeNull();
    });
});

describe('an accepted deletion', () => {
    const fact = (label: string) =>
        screen.getByText(label, { selector: 'dt' }).nextElementSibling;

    it('shows the accept, the last day and that no last notice went out yet', () => {
        renderKit(<DataRequest {...off} />);

        expect(screen.getByText('Switched off')).toBeVisible();
        expect(fact('Accepted')).toHaveTextContent('22/12/2026 10:00 am');
        expect(fact('Can be kept until')).toHaveTextContent('20/02/2027');
        expect(fact('Last notice')).toHaveTextContent('Not sent yet');
        // The answer was given: there is no day to answer by any more.
        expect(screen.queryByText('Due', { selector: 'dt' })).toBeNull();
        expect(screen.queryByText(/^Stopped/)).toBeNull();
    });

    it('a stop says since when and why, in a sentence', () => {
        renderKit(<DataRequest {...stopped} />);

        expect(fact('Last notice')).toHaveTextContent('13/02/2027 9:00 am');
        expect(
            screen.getByText(
                'Stopped: A legal hold is on this person. Nothing can be deleted until it is released.',
            ),
        ).toBeVisible();
        expect(screen.getByText('Since 20/02/2027 11:00 am')).toBeVisible();
    });

    it('the undo needs a reason of 10 characters, without a name or number', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...off} />);

        const card = within(cardOf('Undo the accept'));
        const reason = card.getByRole('textbox', { name: /^Reason/ });

        expect(
            card.getByText(
                'For an accept by mistake. Rafi Ahmed is switched on again at once, and the person is told. The request goes back to "In progress".',
            ),
        ).toBeVisible();
        expect(reason).toHaveAccessibleDescription(
            /Do not write a name or a number\./,
        );
        expect(reason).toHaveAttribute('maxlength', '300');

        await user.type(reason, 'too short');
        await user.click(card.getByRole('button', { name: 'Undo the accept' }));

        expect(post).not.toHaveBeenCalled();
        expect(reason).toHaveAttribute('aria-invalid', 'true');

        await user.clear(reason);
        await user.type(reason, '  Accepted for the wrong request  ');
        await user.click(card.getByRole('button', { name: 'Undo the accept' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            UNDO,
            { reason: 'Accepted for the wrong request' },
            expect.any(Object),
        );
    });

    it('a refused undo is said on the page', () => {
        onPage({ undoAccept: 'This account has already been deleted.' });
        renderKit(<DataRequest {...off} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This account has already been deleted.',
        );
    });

    it('a deletion after a restore that stopped at its last notice can be sent again, with a reason, and not undone', async () => {
        const user = userEvent.setup();
        renderKit(
            <DataRequest
                {...stopped}
                request={{ ...stopped.request, origin: 'restore' }}
                actions={{
                    ...off.actions,
                    undoAccept: null,
                    noticeAgain: AGAIN,
                }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Undo the accept' }),
        ).toBeNull();
        const card = within(cardOf('Send the last notice again'));
        expect(
            card.getByText(/One more text goes to Rafi Ahmed/),
        ).toBeVisible();
        const send = card.getByRole('button', {
            name: 'Send the last notice again',
        });
        await user.click(send);
        expect(post).not.toHaveBeenCalled();

        await user.type(
            card.getByRole('textbox', { name: /^Reason/ }),
            'The number works again',
        );
        await user.click(send);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            AGAIN,
            { reason: 'The number works again' },
            expect.any(Object),
        );
    });

    it('a reader who may not undo gets the facts and no button', () => {
        renderKit(
            <DataRequest
                {...off}
                actions={{ ...off.actions, undoAccept: null }}
            />,
        );

        expect(fact('Can be kept until')).toHaveTextContent('20/02/2027');
        expect(
            screen.queryByRole('button', { name: 'Undo the accept' }),
        ).toBeNull();
    });
});

describe('the queue and the look-up', () => {
    const queue: DataRequestsPageProps = {
        requests: {
            data: [
                {
                    requestId: ID,
                    personName: 'Rafi Ahmed',
                    type: 'deletion',
                    status: 'switched_off' as never,
                    origin: 'request',
                    assignedToName: null,
                    createdAt: '2026-12-01T09:00:00+06:00',
                    dueAt: '2026-12-31T09:00:00+06:00',
                    overdue: false,
                    url: REQUEST_URL,
                },
            ],
            meta: { page: 1, limit: 20, total: 1, last_page: 1 },
            links: {},
        },
        filters: { status: null, type: null, overdue: false, mine: false },
        actions: { openForRemoved: null },
    };

    it('the queue names the state and can show only these', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequests {...queue} />);

        expect(
            within(screen.getByRole('table')).getByText('Switched off'),
        ).toBeVisible();

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Status' }),
            'Switched off',
        );

        expect(get).toHaveBeenCalledWith(
            expect.any(String),
            expect.objectContaining({ filter: { status: 'switched_off' } }),
            expect.any(Object),
        );
    });

    it.each([
        ['en', 'Switched off until 20/02/2027'],
        ['bn', '20/02/2027 পর্যন্ত বন্ধ আছে'],
    ] as const)('the look-up says until which day, %s', (locale, words) => {
        // `switchedOffUntil` joins the type with the patch in the hand-back.
        const account = {
            ...foundAccount,
            status: 'closed' as const,
            switchedOffUntil: '2027-02-20T10:00:00+06:00',
        };

        renderKit(<AccountLookup {...lookupPage} account={account} />, {
            locale,
        });

        expect(screen.getByText(words)).toBeVisible();
    });

    it('the look-up without the day says only that it is switched off', () => {
        renderKit(
            <AccountLookup
                {...lookupPage}
                account={{ ...foundAccount, status: 'closed' }}
            />,
        );

        expect(screen.getByText('Switched off')).toBeVisible();
        expect(screen.queryByText('Closed')).toBeNull();
    });
});
