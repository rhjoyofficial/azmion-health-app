// PA-84 Me and PA-85 Edit profile (WB-27 profile tab, plan-WP-08 decisions 5 to 9): the viewer's own
// person. Completeness with the missing fields, the profile form (only the fields the server lets
// the viewer edit, sent with the row version), NID and address behind a fresh step-up, allergies
// and conditions. Every URL comes from the props.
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
import type { ProfilePageProps } from '@/types/accounts-pages';
import Profile from './profile';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type Callbacks = { onSuccess?: (page: Page) => void };

const props: ProfilePageProps = {
    tabs,
    person: {
        personId: 'p1',
        name: 'Rahima Begum',
        age: 46,
        sex: 'female',
        birthDate: '1980-03-09',
        preferredLanguage: 'bn',
        upazilaId: 'u2',
        bloodGroup: null,
        allergies: [
            {
                id: 'a1',
                substance: 'Penicillin',
                genericName: null,
                reaction: 'Rash',
                severity: 'severe',
                source: 'patient',
                updateUrl: '/app/allergies/a1',
                removeUrl: '/app/allergies/a1',
            },
        ],
        conditions: [
            {
                id: 'c1',
                condition: 'Asthma',
                onsetDate: null,
                status: 'active',
                source: 'doctor',
                updateUrl: null,
                removeUrl: null,
            },
        ],
        nidMasked: '*********4321',
        address: 'House 12, Amtali',
        completenessPct: 83,
        missingFields: ['blood_group'],
    },
    version: 'v-7',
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
    areas: {
        districts: [
            { id: 'd1', name: 'Barguna' },
            { id: 'd2', name: 'Dhaka' },
        ],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'Amtali' },
            { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
            { id: 'u3', districtId: 'd2', name: 'Savar' },
        ],
    },
    languages: ['bn', 'en'],
    ownAccountAge: 16,
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/account',
        saveIdentity: '/app/account/identity',
        showNid: '/app/people/p1/identity',
        addAllergy: '/app/people/p1/allergies',
        addCondition: '/app/people/p1/conditions',
        changePhone: '/app/settings/security',
    },
};

function details() {
    return screen.getByRole('region', { name: 'Personal details' });
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(looks)('profile page, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);

        const { container } = renderKit(<Profile {...props} />, { locale });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation with field errors and a refusal', async () => {
        wear(theme);
        signedIn({
            errors: { name: 'Use letters only.', form: 'Not allowed.' },
        });

        const { container } = renderKit(
            <Profile
                {...props}
                problem={{ code: 'cooloff_active', minutes: 30 }}
            />,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('profile page', () => {
    it('is the Profile tab of the Account area', () => {
        renderKit(<Profile {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'My profile',
        );
        expect(
            within(
                screen.getByRole('navigation', { name: 'Account pages' }),
            ).getByRole('link', { current: 'page' }),
        ).toHaveTextContent('Profile');
    });

    it('shows who it is and how complete the profile is, with what is missing', () => {
        renderKit(<Profile {...props} />);

        const summary = screen.getByRole('region', { name: 'Rahima Begum' });

        expect(summary).toHaveTextContent('46 years');
        expect(summary).toHaveTextContent('Female');
        expect(
            within(summary).getByRole('progressbar', {
                name: 'Profile 83% complete',
            }),
        ).toBeVisible();
        expect(within(summary).getByText('Blood group')).toBeVisible();
    });

    it('saves the profile: PUT with the six fields and the version it was given', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        const form = details();

        await user.selectOptions(
            within(form).getByLabelText(/Blood group/),
            'B+',
        );
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]?.[0]).toBe('/app/account');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'put' });
        expect((visit.mock.calls[0]![1] as { data: unknown }).data).toEqual({
            name: 'Rahima Begum',
            birth_date: '09/03/1980',
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'B+',
            version: 'v-7',
        });
    });

    it('sends only the fields the server lets the viewer edit', async () => {
        const user = userEvent.setup();
        renderKit(
            <Profile
                {...props}
                editable={['preferred_language', 'blood_group']}
            />,
        );

        const form = details();

        expect(within(form).queryByLabelText(/Full name/)).toBeNull();

        await user.click(within(form).getByRole('radio', { name: 'English' }));
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect((visit.mock.calls[0]![1] as { data: unknown }).data).toEqual({
            preferred_language: 'en',
            blood_group: null,
            version: 'v-7',
        });
    });

    it('sends nothing while a field is missing, and lists the problem', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        const form = details();

        await user.clear(within(form).getByLabelText(/Full name/));
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getByRole('link', { name: 'Type the name.' }),
        ).toBeVisible();
    });

    it('refuses an own birth date under the own-account age before sending', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        const form = details();
        const birth = within(form).getByLabelText(/Date of birth/);
        const year = new Date().getFullYear() - 10;

        await user.clear(birth);
        await user.type(birth, `01/01/${year}`);
        await user.click(within(form).getByRole('button', { name: 'Save' }));

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getAllByText(/You must be at least 16 years old\./).length,
        ).toBeGreaterThan(0);
    });

    it('shows saving and sends once', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        const save = within(details()).getByRole('button', { name: 'Save' });

        await user.click(save);
        expect(save).toHaveAttribute('aria-busy', 'true');
        await user.click(save);
        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('shows what the server refused: under the field, for the whole form, the cool-off', () => {
        signedIn({
            errors: { name: 'Use letters only.', form: 'Not allowed.' },
        });
        renderKit(
            <Profile
                {...props}
                problem={{ code: 'cooloff_active', minutes: 30 }}
            />,
        );

        expect(
            within(details()).getByLabelText(/Full name/),
        ).toHaveAccessibleDescription(/Use letters only\./);
        expect(screen.getByText('Not allowed.')).toBeVisible();
        expect(
            screen.getByText(
                'Your PIN was reset recently. You can do this in 30 minutes.',
            ),
        ).toBeVisible();
    });

    it('sends the phone change to the security page', () => {
        renderKit(<Profile {...props} />);

        expect(
            screen.getByRole('link', { name: 'Change phone number' }),
        ).toHaveAttribute('href', '/app/settings/security');
    });

    it('saves a typed NID through the step-up dialog, without the address nobody changed', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        const card = screen.getByRole('region', { name: 'NID and address' });

        await user.click(
            within(card).getByRole('button', { name: 'Change NID or address' }),
        );
        await user.type(
            within(card).getByLabelText(/NID number/),
            '1234567890',
        );
        await user.click(within(card).getByRole('button', { name: 'Save' }));

        expect(visit.mock.calls[0]?.[0]).toBe('/app/account/identity');
        expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'put' });
        expect(visit.mock.calls[0]?.[1]?.data).toEqual({ nid: '1234567890' });

        const callbacks = visit.mock.calls[0]?.[1] as Callbacks;

        act(() =>
            callbacks.onSuccess?.({
                props: { errors: {}, problem: { code: 'step_up_required' } },
            } as unknown as Page),
        );

        const dialog = await screen.findByRole('alertdialog');

        await user.type(
            dialog.querySelector('input') as HTMLInputElement,
            '482913',
        );

        expect(post.mock.calls[0]?.[0]).toBe('/app/step-up');
    });

    it('shows the whole NID only after "Show", from the URL of the props', async () => {
        const fetchMock = vi.fn<(url: string) => Promise<unknown>>(
            async () => ({
                ok: true,
                status: 200,
                json: async () => ({ nid: '1234567894321' }),
            }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

        expect(screen.getByText('*********4321')).toBeVisible();

        await user.click(screen.getByRole('button', { name: 'Show NID' }));

        expect(await screen.findByText('1234567894321')).toBeVisible();
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/app/people/p1/identity');
    });

    it('adds an allergy and a condition to the URLs of the props', async () => {
        const user = userEvent.setup();
        renderKit(<Profile {...props} />);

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

        expect(post.mock.calls[0]?.[0]).toBe('/app/people/p1/allergies');

        const conditions = screen.getByRole('region', {
            name: 'Health conditions',
        });

        expect(conditions).toHaveTextContent('Added by a doctor');
        expect(
            within(conditions).getByRole('link', {
                name: 'Ask for a correction',
            }),
        ).toHaveAttribute('href', '/app/tab/data_rights');
        expect(
            within(conditions).getByRole('button', {
                name: 'Add health condition',
            }),
        ).toBeVisible();
    });

    it('is read-only where the server allows no edit', () => {
        renderKit(<Profile {...props} editable={[]} />);

        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Add allergy' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Change NID or address' }),
        ).toBeNull();
        expect(
            screen.getByRole('region', { name: 'Personal details' }),
        ).toHaveTextContent('Barguna Sadar');
    });
});
