// A switched-off person on the account pages (plan-WP-08 decisions 33, 49 and 51, CR-28): "My data
// rights" says that a deletion was accepted, until which day the record can still be kept, and lets
// a parent keep a child's record; it says the days, and the two waits of a parent who is alone,
// before anybody asks. In the family and on the caregivers page somebody else reads "Not in use
// now", with no way in and no reason; only a managing adult gets "Keep" and the day. Every day
// comes from the server.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    caregiversProps,
    dataRequest,
    dataRightsProps,
    familyProps,
    noRows,
    nusrat,
    rahima,
} from '@/kit/test/account-pages';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    CaregiversPageProps,
    DataRequestRow,
    DataRightsPageProps,
    FamilyMemberRow,
    FamilyPageProps,
} from '@/types/accounts-pages';
import Caregivers from './caregivers';
import DataRights from './data-rights';
import Family from './family';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const KEEP = '/app/data-requests/r7/keep';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, '/app/account/data-rights');
});

/** The deletion of a child's record, accepted: `switched_off` joins the type at the merge. */
function off(
    over: Partial<NonNullable<DataRequestRow['switchedOff']>> = {},
): DataRequestRow {
    return dataRequest({
        requestId: 'r7',
        person: nusrat,
        type: 'deletion',
        status: 'switched_off' as never,
        switchedOff: {
            eraseAfter: '2027-02-20T10:00:00+06:00',
            datePassed: false,
            keepUrl: KEEP,
            ...over,
        },
    });
}

function withRows(...rows: DataRequestRow[]): DataRightsPageProps {
    return {
        ...dataRightsProps,
        deletionWaitDays: 45,
        requests: {
            ...noRows,
            data: rows,
            meta: { ...noRows.meta, total: rows.length },
        },
    };
}

const row = (kind = 'Deletion of the account and data') => {
    const item = screen
        .getByRole('heading', { level: 3, name: kind })
        .closest('li');

    return within(item as HTMLLIElement);
};

const member = (over: Partial<FamilyMemberRow>): FamilyMemberRow => ({
    memberId: 'm1',
    personId: 'p2',
    name: 'Nusrat Jahan',
    role: 'dependant',
    relationship: 'daughter',
    joinedAt: '2026-11-05T09:00:00+06:00',
    isMe: false,
    consentNeeded: false,
    consentUrl: null,
    ownAccountOffered: false,
    url: null,
    removeUrl: null,
    makeHolderUrl: null,
    ...over,
});

function familyOf(...members: FamilyMemberRow[]): FamilyPageProps {
    const [group] = familyProps.groups;

    return {
        ...familyProps,
        groups: group ? [{ ...group, members }] : [],
    };
}

const childOff = member({
    notInUse: true,
    keep: { url: KEEP, until: '2027-02-20T10:00:00+06:00' },
});

const cares: CaregiversPageProps = {
    ...caregiversProps,
    given: [
        {
            linkId: 'l1',
            person: rahima,
            caregiverName: 'Karim Uddin',
            scopes: ['bookings'],
            formClosed: false,
            validUntil: null,
            acceptedAt: '2026-11-05T09:00:00+06:00',
            url: '/app/people/p1/caregivers/l1',
            removeUrl: '/app/people/p1/caregivers/l1',
            notInUse: true,
        },
    ],
    notInUseCaringFor: [
        {
            linkId: 'l2',
            name: 'Farida Khatun',
            removeUrl: '/app/caregiver-links/l2',
        },
    ],
};

describe.each(looks)('switched off, %s, %s', (locale, theme) => {
    it.each([
        ['the requests', <DataRights key="a" {...withRows(off())} />],
        [
            'the requests, the date passed',
            <DataRights key="b" {...withRows(off({ datePassed: true }))} />,
        ],
        ['the family', <Family key="c" {...familyOf(childOff)} />],
        ['the caregivers', <Caregivers key="d" {...cares} />],
    ])('has no axe violation: %s', async (_page, page) => {
        wear(theme);

        const { container } = renderKit(page, { locale });

        await expectNoAxeViolations(container);
    });
});

describe('my data rights: an accepted deletion', () => {
    it('says that the record is switched off, until which day it can be kept, and what comes after', () => {
        renderKit(<DataRights {...withRows(off())} />);

        expect(row().getByText('Switched off')).toBeVisible();
        expect(row().getByText('Can be kept until 20/02/2027')).toBeVisible();
        expect(
            row().getByText(
                'Nobody it was shared with, and nobody in the family, can open the record of Nusrat Jahan now. After 20/02/2027 it is deleted for good.',
            ),
        ).toBeVisible();
    });

    it('is answered: no day to answer by, no "we have started", no cancel', () => {
        renderKit(
            <DataRights {...withRows({ ...off(), origin: 'operations' })} />,
        );

        expect(row().queryByText('We answer by')).toBeNull();
        expect(row().queryByText(/You can still cancel/)).toBeNull();
        expect(row().queryByText(/You cannot cancel this request/)).toBeNull();
        expect(
            row().queryByRole('button', { name: 'Cancel request' }),
        ).toBeNull();
    });

    it('keeps the record with one press, to the address of the server', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...withRows(off())} />);

        await user.click(
            row().getByRole('button', {
                name: 'Keep the record of Nusrat Jahan',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(KEEP);
    });

    it('after the day it says so, and the record can still be kept', () => {
        renderKit(<DataRights {...withRows(off({ datePassed: true }))} />);

        expect(
            row().getByText(
                'The date 20/02/2027 has passed. The data of Nusrat Jahan has not been deleted yet. You can still keep the record.',
            ),
        ).toBeVisible();
        expect(row().queryByText(/Can be kept until/)).toBeNull();
        expect(
            row().getByRole('button', {
                name: 'Keep the record of Nusrat Jahan',
            }),
        ).toBeVisible();
    });

    it('without an address there is no Keep, and nothing says "you can"', () => {
        renderKit(
            <DataRights
                {...withRows(off({ datePassed: true, keepUrl: null }))}
            />,
        );

        expect(row().queryByRole('button')).toBeNull();
        expect(row().queryByText(/You can still keep/)).toBeNull();
        expect(
            row().getByText(
                'The date 20/02/2027 has passed. The data of Nusrat Jahan has not been deleted yet.',
            ),
        ).toBeVisible();
    });
});

describe('my data rights: before somebody asks for a deletion', () => {
    const card = () =>
        within(
            screen.getByRole('region', { name: 'Delete the account and data' }),
        );

    it('says the days of the server, on the card and again in the confirm', async () => {
        const user = userEvent.setup();
        const days =
            'After we accept, the account is switched off. You have 45 days to sign in and press Keep. Then the data is deleted for good.';
        renderKit(<DataRights {...withRows()} />);

        expect(card().getByText(days)).toBeVisible();

        await user.click(
            screen.getByRole('button', {
                name: 'Ask to delete my account and data',
            }),
        );

        const dialog = screen.getByRole('alertdialog');

        expect(dialog).toHaveTextContent(days);
        expect(dialog).toHaveTextContent(
            'You can cancel the request on this page until we accept it.',
        );
        expect(dialog).not.toHaveTextContent('until we have done it');
    });

    it('for a child: a parent keeps the record here, nobody signs in for it', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...withRows()} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'For whom' }),
            'p2',
        );

        expect(
            card().getByText(
                'After we accept, the record of Nusrat Jahan is switched off. You have 45 days to press Keep on this page. Then the data is deleted for good.',
            ),
        ).toBeVisible();
        expect(card().queryByText(/sign in/)).toBeNull();
    });

    it('a parent who is alone reads about the two waits, for the own account only', async () => {
        const user = userEvent.setup();
        const given = withRows();
        const [me, ...others] = given.people;
        const two =
            'You are the only adult who looks after Nusrat Jahan, Tuni. Their record must be deleted first, with its own 45 days to come back. Only after that can we switch off your own account. These are two waits, one after the other.';
        renderKit(
            <DataRights
                {...given}
                people={
                    me
                        ? [
                              {
                                  ...me,
                                  soleManagerOf: ['Nusrat Jahan', 'Tuni'],
                              },
                              ...others,
                          ]
                        : []
                }
            />,
        );

        expect(card().getByText(two)).toBeVisible();

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'For whom' }),
            'p2',
        );

        expect(screen.queryByText(two)).toBeNull();
    });

    it('nobody else reads about two waits', () => {
        const given = withRows();
        const [me, ...others] = given.people;
        renderKit(
            <DataRights
                {...given}
                people={me ? [{ ...me, soleManagerOf: [] }, ...others] : []}
            />,
        );

        expect(screen.queryByText(/two waits/)).toBeNull();
    });

    it('says how long a sealed copy may still hold what was deleted', () => {
        renderKit(<DataRights {...withRows()} copyDays={35} />);

        expect(
            screen.getByText(/backup copies.*gone 35 days after/),
        ).toBeVisible();
    });

    it('never says a number the server did not send', () => {
        renderKit(<DataRights {...withRows()} deletionWaitDays={undefined} />);

        expect(screen.queryByText(/days to/)).toBeNull();
        expect(screen.queryByText(/undefined|\{days\}/)).toBeNull();
    });
});

describe('the family with somebody switched off', () => {
    it('a manager reads until which day, and keeps the record with one press', async () => {
        const user = userEvent.setup();
        renderKit(<Family {...familyOf(childOff)} />);

        expect(screen.getByText('Not in use now')).toBeVisible();
        expect(screen.getByText('Can be kept until 20/02/2027')).toBeVisible();

        await user.click(
            screen.getByRole('button', {
                name: 'Keep the record of Nusrat Jahan',
            }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(KEEP);
    });

    it('anybody else reads only that the person is not in use now', () => {
        renderKit(
            <Family
                {...familyOf(
                    member({
                        name: 'Karim Uddin',
                        role: 'adult',
                        relationship: 'spouse',
                        notInUse: true,
                        keep: null,
                    }),
                )}
            />,
        );

        expect(screen.getByText('Not in use now')).toBeVisible();
        expect(screen.queryByText(/Can be kept/)).toBeNull();
        expect(screen.queryByRole('button', { name: /Keep/ })).toBeNull();
        expect(screen.queryByText(/delet/i)).toBeNull();
    });

    it('says nothing of the kind about a member who is there', () => {
        renderKit(<Family {...familyOf(member({}))} />);

        expect(screen.queryByText('Not in use now')).toBeNull();
    });
});

describe('the caregivers page with somebody switched off', () => {
    it('a link I gave to them: not in use now, only the end of the link', () => {
        renderKit(<Caregivers {...cares} given={cares.given} />);

        const item = within(
            screen
                .getByRole('heading', { level: 3, name: 'Karim Uddin' })
                .closest('li') as HTMLLIElement,
        );

        expect(item.getByText('Not in use now')).toBeVisible();
        expect(item.queryByRole('link')).toBeNull();
        expect(
            item.getAllByRole('button').map((button) => button.textContent),
        ).toEqual(['Remove link']);
    });

    it('a person I care for: the name, no way in, no reason, and the end of the link', async () => {
        const user = userEvent.setup();
        renderKit(<Caregivers {...cares} />);

        const item = within(
            screen
                .getByRole('heading', { level: 3, name: 'Farida Khatun' })
                .closest('li') as HTMLLIElement,
        );

        expect(item.getByText('Not in use now')).toBeVisible();
        expect(item.queryByRole('link')).toBeNull();
        expect(
            screen.queryByText('You are not a caregiver for anyone.'),
        ).toBeNull();

        await user.click(item.getByRole('button', { name: 'Remove link' }));

        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove link',
            }),
        );

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            '/app/caregiver-links/l2',
            expect.objectContaining({ method: 'delete' }),
        );
    });
});
