// PA-86 open member and PA-85 for another person (plan-WP-08 decisions 5, 7, 9, 13 and 48): one page
// for a dependant or an adult of a common group and for a person the viewer cares for. What the
// viewer may read is shown, what the viewer may edit is a form, and nothing else is there. A birth
// date that makes a dependant an adult asks for the declaration, when the server says so.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, stepUp, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { FamilyMemberPageProps } from '@/types/accounts-pages';
import FamilyMember from './family-member';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const areas = {
    districts: [{ id: 'd1', name: 'Barguna' }],
    upazilas: [
        { id: 'u1', districtId: 'd1', name: 'Amtali' },
        { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
    ],
};

/** A family manager opens a dependant: every key is there and every field can be edited. */
const managed: FamilyMemberPageProps = {
    seenBy: [],
    person: {
        personId: 'p2',
        name: 'Nusrat Jahan',
        age: 9,
        sex: 'female',
        birthDate: '2017-06-01',
        preferredLanguage: 'bn',
        upazilaId: 'u2',
        bloodGroup: 'A+',
        allergies: [],
        conditions: [],
        nidMasked: null,
        address: null,
        completenessPct: 100,
        missingFields: [],
    },
    membership: {
        groupId: 'g1',
        groupName: "Rahima's family",
        role: 'dependant',
        relationship: 'daughter',
        joinedAt: '2026-11-02T08:00:00Z',
    },
    version: 'v-3',
    editable: [
        'display_name',
        'birth_date',
        'sex',
        'preferred_language',
        'upazila_id',
        'blood_group',
        'allergies',
        'conditions',
        'nid',
        'address',
    ],
    areas,
    languages: ['bn', 'en'],
    declaration: {
        key: 'dependant_permission',
        version: 3,
        locale: 'en',
        required: true,
        title: 'Permission to manage care',
        body: ['The adult agrees that you manage their care.'],
        isDraft: false,
    },
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/people/p2',
        saveIdentity: '/app/people/p2/identity',
        showNid: null,
        addAllergy: '/app/people/p2/allergies',
        addCondition: '/app/people/p2/conditions',
        sharing: '/app/people/p2/sharing',
        consents: '/app/people/p2/consents',
        ownAccount: null,
        corrections: null,
        back: '/app/family',
    },
};

/** A caregiver with `act_for` and `prescriptions` opens the person they care for. */
const caredFor: FamilyMemberPageProps = {
    seenBy: [],
    person: {
        personId: 'p3',
        name: 'Farid Ahmed',
        age: 71,
        sex: 'male',
        preferredLanguage: 'bn',
        upazilaId: 'u1',
        bloodGroup: 'O+',
        allergies: [
            {
                id: 'a1',
                substance: 'Aspirin',
                genericName: null,
                reaction: null,
                severity: 'moderate',
                source: 'patient',
                updateUrl: null,
                removeUrl: null,
            },
        ],
        conditions: [],
    },
    membership: null,
    version: 'v-9',
    editable: ['preferred_language', 'upazila_id'],
    areas,
    languages: ['bn', 'en'],
    declaration: null,
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/people/p3',
        saveIdentity: null,
        showNid: null,
        addAllergy: null,
        addCondition: null,
        sharing: null,
        consents: null,
        ownAccount: null,
        corrections: null,
        back: '/app/caregivers',
    },
};

/** Another adult of the group who shares only the display identity. */
const reader: FamilyMemberPageProps = {
    seenBy: [],
    person: { personId: 'p4', name: 'Karim Uddin', age: 48, sex: 'male' },
    membership: {
        groupId: 'g1',
        groupName: "Rahima's family",
        role: 'adult',
        relationship: 'spouse',
        joinedAt: '2026-11-02T08:00:00Z',
    },
    version: null,
    editable: [],
    areas: null,
    languages: ['bn', 'en'],
    declaration: null,
    stepUp,
    problem: null,
    actions: {
        saveProfile: null,
        saveIdentity: null,
        showNid: null,
        addAllergy: null,
        addCondition: null,
        sharing: null,
        consents: null,
        ownAccount: null,
        corrections: null,
        back: '/app/family',
    },
};

function details() {
    return screen.getByRole('region', { name: 'Personal details' });
}

function sent(index = 0) {
    return (visit.mock.calls[index]![1] as { data: unknown }).data;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe.each(looks)('family member page, %s, %s', (locale, theme) => {
    it('has no axe violation for a manager, a caregiver and a reader', async () => {
        wear(theme);

        for (const props of [managed, caredFor, reader]) {
            const { container, unmount } = renderKit(
                <FamilyMember {...props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
            unmount();
        }
    });

    it('has no axe violation while the declaration is asked for', async () => {
        wear(theme);
        signedIn({ errors: { declaration: 'Confirm that they agreed.' } });

        const { container } = renderKit(<FamilyMember {...managed} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });
});

describe('family member page', () => {
    it('names the person, the group, the role and the relation, with the way back', () => {
        renderKit(<FamilyMember {...managed} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Nusrat Jahan',
        );

        const who = screen.getByRole('region', { name: 'Nusrat Jahan' });

        expect(who).toHaveTextContent('9 years');
        expect(who).toHaveTextContent('Female');
        expect(who).toHaveTextContent("Rahima's family");
        expect(who).toHaveTextContent('Dependant');
        expect(who).toHaveTextContent('Daughter');
        expect(
            within(who).getByRole('progressbar', {
                name: 'Profile 100% complete',
            }),
        ).toBeVisible();
        expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
            'href',
            '/app/family',
        );
    });

    it('a manager saves the profile: PUT with the fields and the version', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...managed} />);

        const form = details();
        const name = within(form).getByLabelText(/Full name/);

        await user.clear(name);
        await user.type(name, 'Nusrat Jahan Mim');
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p2');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'put' });
        expect(sent()).toEqual({
            name: 'Nusrat Jahan Mim',
            birth_date: '01/06/2017',
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'A+',
            version: 'v-3',
        });
    });

    it('sends nothing while a field is missing, shows saving and sends once', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...managed} />);

        const form = details();
        const name = within(form).getByLabelText(/Full name/);
        const save = within(form).getByRole('button', { name: 'Save' });

        await user.clear(name);
        await user.click(save);

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getByRole('link', { name: 'Type the name.' }),
        ).toBeVisible();

        await user.type(name, 'Nusrat');
        await user.click(save);
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('sends the version its values came with, never a newer one beside old values', async () => {
        const user = userEvent.setup();
        const view = renderKit(<FamilyMember {...managed} />);

        // Another manager saved in between: fresh props arrive while this form keeps its state.
        view.rerender(
            <FamilyMember
                {...managed}
                version="v-4"
                person={{
                    ...managed.person,
                    name: 'Nusrat J. Mim',
                    bloodGroup: 'B+',
                }}
            />,
        );
        await user.click(
            within(details()).getByRole('button', { name: 'Save' }),
        );

        // The old values go with the OLD version, so the server answers stale_write.
        expect(sent()).toMatchObject({
            name: 'Nusrat Jahan',
            blood_group: 'A+',
            version: 'v-3',
        });
    });

    it('takes the saved values and their version as the new start after a save', async () => {
        const user = userEvent.setup();
        const view = renderKit(<FamilyMember {...managed} />);
        const fresh = {
            ...managed,
            version: 'v-4',
            person: { ...managed.person, bloodGroup: 'B+' as const },
        };

        await user.selectOptions(
            within(details()).getByLabelText(/Blood group/),
            'B+',
        );
        await user.click(
            within(details()).getByRole('button', { name: 'Save' }),
        );
        expect(sent()).toMatchObject({ blood_group: 'B+', version: 'v-3' });

        const callbacks = visit.mock.calls[0]?.[1] as {
            onSuccess?: (page: Page) => void;
            onFinish?: () => void;
        };

        view.rerender(<FamilyMember {...fresh} />);
        act(() => {
            callbacks.onSuccess?.({
                props: { ...fresh, errors: {}, problem: null },
            } as unknown as Page);
            callbacks.onFinish?.();
        });
        await user.click(
            within(details()).getByRole('button', { name: 'Save' }),
        );

        expect(sent(1)).toMatchObject({ blood_group: 'B+', version: 'v-4' });
    });

    it('shows no declaration until the server asks for it', () => {
        renderKit(<FamilyMember {...managed} />);

        expect(
            screen.queryByRole('checkbox', {
                name: /has agreed that I manage/,
            }),
        ).toBeNull();
    });

    it('asks for the declaration when the server says so, and sends it with its version', async () => {
        signedIn({ errors: { declaration: 'Confirm that they agreed.' } });

        const user = userEvent.setup();
        renderKit(
            <FamilyMember
                {...managed}
                seenBy={[{ id: 'm2', name: 'Selina Begum' }]}
            />,
        );

        const form = details();
        expect(form).toHaveTextContent(
            'These people will also see and manage the health record of Nusrat Jahan: Selina Begum.',
        );
        const tick = within(form).getByRole('checkbox', {
            name: /Nusrat Jahan has agreed that I manage their health care on Dorodi/,
        });

        expect(
            within(form).getAllByText('Confirm that they agreed.').length,
        ).toBeGreaterThan(0);

        await user.click(tick);
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(sent()).toEqual({
            name: 'Nusrat Jahan',
            birth_date: '01/06/2017',
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'A+',
            version: 'v-3',
            declaration: true,
            seen_by: ['m2'],
            versions: { dependant_permission: 3 },
            shownLocale: 'en',
        });
    });

    it('does not send while the declaration asked for is not ticked', async () => {
        signedIn({ errors: { declaration: 'Confirm that they agreed.' } });

        const user = userEvent.setup();
        renderKit(<FamilyMember {...managed} />);

        await user.click(
            within(details()).getByRole('button', { name: 'Save' }),
        );

        expect(visit).not.toHaveBeenCalled();
    });

    it('a caregiver with "act for" edits only the two fields allowed', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...caredFor} />);

        const form = details();

        expect(within(form).queryByLabelText(/Full name/)).toBeNull();
        expect(within(form).queryByLabelText(/Date of birth/)).toBeNull();
        expect(form).toHaveTextContent('O+');

        await user.selectOptions(within(form).getByLabelText(/Upazila/), 'u2');
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p3');
        expect(sent()).toEqual({
            upazila_id: 'u2',
            preferred_language: 'bn',
            version: 'v-9',
        });
    });

    it('a caregiver reads the allergies but cannot change them, and sees no NID card', () => {
        renderKit(<FamilyMember {...caredFor} />);

        const allergies = screen.getByRole('region', { name: 'Allergies' });

        expect(allergies).toHaveTextContent('Aspirin');
        expect(within(allergies).queryByRole('button')).toBeNull();
        expect(
            screen.queryByRole('region', { name: 'NID and address' }),
        ).toBeNull();
        expect(screen.getByText('You care for this person.')).toBeVisible();
    });

    it('a reader sees the display identity and nothing to change', () => {
        renderKit(<FamilyMember {...reader} />);

        const who = screen.getByRole('region', { name: 'Karim Uddin' });

        expect(who).toHaveTextContent('48 years');
        expect(who).toHaveTextContent('Adult');
        expect(who).toHaveTextContent('Husband or wife');
        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(screen.queryByRole('region', { name: 'Allergies' })).toBeNull();
        expect(
            screen.queryByRole('region', { name: 'Health conditions' }),
        ).toBeNull();
        expect(screen.queryByRole('progressbar')).toBeNull();
    });

    it('a manager adds an allergy and a condition for the person', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...managed} />);

        const allergies = screen.getByRole('region', { name: 'Allergies' });

        await user.click(
            within(allergies).getByRole('button', { name: 'Add allergy' }),
        );
        await user.type(
            within(allergies).getByLabelText(/What causes it/),
            'Dust',
        );
        await user.click(
            within(allergies).getByRole('button', { name: 'Save' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p2/allergies');
        expect(
            within(
                screen.getByRole('region', { name: 'Health conditions' }),
            ).getByRole('button', { name: 'Add health condition' }),
        ).toBeVisible();
    });

    it('a manager saves NID and address to the URL of the props', async () => {
        const user = userEvent.setup();
        renderKit(<FamilyMember {...managed} />);

        const card = screen.getByRole('region', { name: 'NID and address' });

        await user.click(
            within(card).getByRole('button', { name: 'Change NID or address' }),
        );
        await user.type(within(card).getByLabelText(/Address/), 'House 4');
        await user.click(within(card).getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0]?.[0]).toBe('/app/people/p2/identity');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            method: 'put',
            data: { address: 'House 4' },
        });
    });

    it('links to sharing and consent history, and offers the own account when it is time', () => {
        const { unmount } = renderKit(<FamilyMember {...managed} />);

        expect(
            screen.getByRole('link', { name: 'Privacy and sharing' }),
        ).toHaveAttribute('href', '/app/people/p2/sharing');
        expect(
            screen.getByRole('link', { name: 'Consent history' }),
        ).toHaveAttribute('href', '/app/people/p2/consents');
        expect(
            screen.queryByRole('link', { name: 'Move to own account' }),
        ).toBeNull();
        unmount();

        renderKit(
            <FamilyMember
                {...managed}
                actions={{
                    ...managed.actions,
                    ownAccount: '/app/people/p2/own-account',
                }}
            />,
        );

        expect(
            screen.getByText('Nusrat Jahan can now have their own account'),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Move to own account' }),
        ).toHaveAttribute('href', '/app/people/p2/own-account');
    });

    it('leads a reader to the health records when the server says that they open', () => {
        const records = () =>
            screen
                .queryAllByRole('link', { name: 'Health records' })
                .filter((link) => link.closest('main'));
        const { unmount } = renderKit(
            <FamilyMember
                {...reader}
                actions={{
                    ...reader.actions,
                    vault: '/app/people/p7/vault',
                }}
            />,
        );
        expect(records()).toHaveLength(1);
        expect(records()[0]).toHaveAttribute('href', '/app/people/p7/vault');
        unmount();

        renderKit(<FamilyMember {...reader} />);
        expect(records()).toEqual([]);
    });

    it('offers no such links to a reader', () => {
        renderKit(<FamilyMember {...reader} />);

        expect(
            screen.queryByRole('link', { name: 'Privacy and sharing' }),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Consent history' }),
        ).toBeNull();
    });

    it('shows a refusal of the whole form and the cool-off', () => {
        signedIn({ errors: { form: 'You may not change this field.' } });
        renderKit(
            <FamilyMember
                {...managed}
                problem={{ code: 'cooloff_active', minutes: 45 }}
            />,
        );

        expect(
            screen.getByText('You may not change this field.'),
        ).toBeVisible();
        expect(
            screen.getByText(
                'Your PIN was reset recently. You can do this in 45 minutes.',
            ),
        ).toBeVisible();
    });
});
