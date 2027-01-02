// Whose record is this page about (review of group E1: H1, H5, point e, LOW 1)? Words typed for one
// person never reach another, the "Acting for" bar names the person of the PAGE and not the one
// picked on the home page, and a link that names a person opens the page on that person.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import {
    accessLogProps,
    caregiverLinkProps,
    caregiversProps,
    consentsProps,
    dataRightsProps,
    familyProps,
    inviteAdultProps,
    memberProps,
    nusrat,
    ownAccountProps,
    profileProps,
    sharingProps,
} from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import AccessLog from './access-log';
import CaregiverLink from './caregiver-link';
import Caregivers from './caregivers';
import ConsentRenewPerson from './consent-renew-person';
import Consents from './consents';
import DataRights from './data-rights';
import Family from './family';
import FamilyMember from './family-member';
import InviteAdult from './invite-adult';
import OwnAccount from './own-account';
import Profile from './profile';
import Sharing from './sharing';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const box = () =>
    screen.getByRole('textbox', { name: /What is wrong, and what is right\?/ });
const person = () => screen.getByRole('combobox', { name: 'For whom' });
const bar = () =>
    document.querySelector('[data-acting-for="person"]')?.textContent ?? null;

beforeEach(() => {
    vi.clearAllMocks();
    // On the home page the viewer picked their father: no Account page may name him.
    signedIn({ pickedPerson: { personId: 'p7', name: 'Karim Uddin' } });
});

describe('data rights: words about one person stay with that person', () => {
    it('empties the correction box when another person is chosen', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} />);

        await user.type(box(), 'The asthma line is wrong.');
        await user.selectOptions(person(), 'p2');

        expect(box()).toHaveValue('');
        expect(post).not.toHaveBeenCalled();
    });

    it('names the person in the correction card when it is not the viewer', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} />);

        expect(
            screen.getByRole('region', { name: 'Ask for a correction' }),
        ).toBeVisible();

        await user.selectOptions(person(), 'p2');

        expect(
            screen.getByRole('region', {
                name: 'Ask for a correction for Nusrat Jahan',
            }),
        ).toBeVisible();
    });

    it('takes "Request received" away when another person is chosen', async () => {
        const user = userEvent.setup();
        renderKit(<DataRights {...dataRightsProps} />);

        await user.type(box(), 'My blood group is B+.');
        await user.click(
            screen.getByRole('button', { name: 'Ask for a correction' }),
        );

        const callbacks = post.mock.calls[0]?.[2] as {
            onSuccess: (page: Page) => void;
            onFinish: () => void;
        };

        act(() => {
            callbacks.onSuccess({
                props: { errors: {}, problem: null },
            } as unknown as Page);
            callbacks.onFinish();
        });
        expect(screen.getByText('We have received your request')).toBeVisible();

        await user.selectOptions(person(), 'p2');

        expect(screen.queryByText('We have received your request')).toBeNull();
    });

    it('starts on the person the link named, and on the viewer without one', () => {
        const view = renderKit(
            <DataRights {...dataRightsProps} selectedPersonId="p2" />,
        );

        expect(person()).toHaveValue('p2');
        view.unmount();

        renderKit(<DataRights {...dataRightsProps} />);

        expect(person()).toHaveValue('p1');
    });
});

describe('a member: "Ask for a correction" opens on that member', () => {
    const doctorsRows = {
        ...memberProps,
        person: {
            ...memberProps.person,
            allergies: [
                {
                    id: 'a1',
                    substance: 'Penicillin',
                    genericName: null,
                    reaction: null,
                    severity: 'mild' as const,
                    source: 'doctor' as const,
                    updateUrl: null,
                    removeUrl: null,
                },
            ],
            conditions: [
                {
                    id: 'c1',
                    condition: 'Asthma',
                    onsetDate: null,
                    status: 'active' as const,
                    source: 'doctor' as const,
                    updateUrl: null,
                    removeUrl: null,
                },
            ],
        },
    };

    it('on a line of both lists', () => {
        renderKit(<FamilyMember {...doctorsRows} />);

        for (const name of ['Allergies', 'Health conditions']) {
            expect(
                within(screen.getByRole('region', { name })).getByRole('link', {
                    name: 'Ask for a correction',
                }),
            ).toHaveAttribute('href', '/app/account/data-rights?person=p2');
        }
    });

    it('but not for a reader, who gets no address', () => {
        renderKit(
            <FamilyMember
                {...doctorsRows}
                actions={{ ...doctorsRows.actions, corrections: null }}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'Ask for a correction' }),
        ).toBeNull();
    });
});

describe('the "Acting for" bar of the Account pages', () => {
    const own: [string, () => ReactElement][] = [
        ['profile', () => <Profile {...profileProps} />],
        ['family', () => <Family {...familyProps} />],
        ['invite an adult', () => <InviteAdult {...inviteAdultProps} />],
        ['caregivers', () => <Caregivers {...caregiversProps} />],
        ['a caregiver link', () => <CaregiverLink {...caregiverLinkProps} />],
        ['the own sharing', () => <Sharing {...sharingProps} />],
        ['access log', () => <AccessLog {...accessLogProps} />],
        ['the own consents', () => <Consents {...consentsProps} />],
        ['data rights', () => <DataRights {...dataRightsProps} />],
    ];

    it.each(own)('is not there on %s, whoever was picked', (_, render) => {
        renderKit(render());

        expect(bar()).toBeNull();
    });

    const others: [string, () => ReactElement][] = [
        ['a dependant', () => <FamilyMember {...memberProps} />],
        [
            'the move to an own account',
            () => <OwnAccount {...ownAccountProps} />,
        ],
        [
            'the consent of a dependant',
            () => (
                <ConsentRenewPerson
                    person={nusrat}
                    documents={[]}
                    own={false}
                    aiListeningOff={false}
                    problem={null}
                    actions={{
                        submit: '/app/people/p2/consents/renew',
                        back: '/app/family',
                    }}
                />
            ),
        ],
        [
            'the consents of a dependant',
            () => <Consents {...consentsProps} person={nusrat} />,
        ],
        [
            'the sharing of a dependant',
            () => <Sharing {...sharingProps} person={nusrat} />,
        ],
    ];

    it.each(others)('names the person of the page: %s', (_, render) => {
        renderKit(render());

        expect(bar()).toBe('Acting for Nusrat Jahan');
    });

    it('is not there for a reader who may change nothing', () => {
        renderKit(
            <FamilyMember
                {...memberProps}
                editable={[]}
                actions={{ ...memberProps.actions, saveProfile: null }}
            />,
        );

        expect(bar()).toBeNull();
    });
});
