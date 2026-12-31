// AD-64 the health worker beside a patient (plan-WP-24 decisions 20 to 22): each step shows only its own part, the number goes in the
// body of a POST and never comes back, "not found" gives no reason. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { HelpPageProps } from '@/types/assist-pages';
import HelpAPatient from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const look: HelpPageProps = {
    step: 'look',
    lookup: null,
    people: [],
    sessions: [],
    ended: { rows: [], newerUrl: null, olderUrl: null },
    form: null,
    register: null,
    family: null,
    problem: null,
    codeMinutes: 5,
    actions: {
        lookUp: '/hw/lookup',
        sendCode: '/hw/sessions',
        checkCode: '/hw/sessions/verify',
        pick: '/hw/sessions/person',
        startOver: '/hw/start-over',
        register: '/hw/patients',
        sendRegisterCode: '/hw/patients/code',
        agree: '/hw/patients/verify',
        family: '/hw/patients/family',
    },
};
const form: HelpPageProps['form'] = {
    areas: {
        districts: [{ id: 'd1', name: 'Dhaka' }],
        upazilas: [{ id: 'u1', districtId: 'd1', name: 'Savar' }],
    },
    languages: ['bn', 'en'],
    ownAccountAge: 18,
};
const person = {
    name: 'Amena Khatun',
    birthDate: '1950-05-01',
    sex: 'female',
    upazilaId: 'u1',
    preferredLanguage: 'bn',
} as const;
const text = <Key extends string>(key: Key, required: boolean) => ({
    key,
    version: 3,
    locale: 'bn' as const,
    required,
    title: `Text ${key}`,
    body: ['One paragraph.'],
    isDraft: false,
});
const agree: HelpPageProps = {
    ...look,
    step: 'agree',
    lookup: { match: false, initials: null },
    form,
    register: {
        person,
        documents: [
            text('signup_required', true),
            text('signup_optional', false),
        ],
    },
};
const family: HelpPageProps = {
    ...agree,
    step: 'family',
    register: null,
    family: { person, holder: 'Karim Uddin', declaration: null },
};
const steps: Record<string, HelpPageProps> = {
    look,
    'not found': { ...look, lookup: { match: false, initials: null } },
    found: {
        ...look,
        step: 'found',
        lookup: { match: true, initials: 'R. B.' },
    },
    code: { ...look, step: 'code', lookup: { match: true, initials: 'R. B.' } },
    pick: {
        ...look,
        step: 'pick',
        lookup: { match: true, initials: 'R. B.' },
        people: [
            { id: 'p1', name: 'Rahima Begum', isHolder: true },
            { id: 'p2', name: 'Tuni', isHolder: false },
        ],
    },
    'not found, may register': {
        ...look,
        lookup: { match: false, initials: null },
        form,
    },
    agree,
    family,
    'family of a grown-up': {
        ...family,
        family: {
            person,
            holder: 'Karim Uddin',
            declaration: text('dependant_permission', true),
        },
    },
    ended: {
        ...look,
        ended: {
            rows: [
                {
                    id: 's2',
                    initials: 'K. U.',
                    startedAt: '2027-01-10T06:00:00Z',
                    how: 'patient',
                },
                {
                    id: 's3',
                    initials: null,
                    startedAt: '2027-01-09T06:00:00Z',
                    how: 'time',
                },
            ],
            newerUrl: null,
            olderUrl: '/hw?page=2',
        },
    },
    open: {
        ...look,
        sessions: [
            {
                id: 's1',
                name: 'Karim Uddin',
                endsAt: '2027-01-15T12:00:00Z',
                endUrl: '/hw/sessions/s1/end',
            },
        ],
    },
};

const sent = () => post.mock.calls.map(([url, data]) => [url, data]);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/hw', { permissions: ['accounts.assist.lookup_phone'] });
});

describe.each(LOOKS.map((wanted) => [lookName(wanted), wanted] as const))(
    'the page of a health worker, %s',
    (_name, wanted) => {
        it.each(Object.keys(steps))('%s has no axe violation', async (step) => {
            applyTheme(wanted.theme);
            const { container } = renderKit(
                <HelpAPatient {...steps[step]!} />,
                {
                    locale: wanted.locale,
                },
            );

            await expectNoAxeViolations(container);
        });
    },
);

it('sends the whole number in the body, and nothing when it is no number', async () => {
    renderKit(<HelpAPatient {...look} />);
    await userEvent.click(screen.getByRole('button', { name: 'Look up' }));
    expect(sent()).toEqual([]);

    await userEvent.type(
        screen.getByRole('textbox', { name: /Mobile number/ }),
        '01712345678',
    );
    await userEvent.click(screen.getByRole('button', { name: 'Look up' }));

    expect(sent()).toEqual([['/hw/lookup', { phone: '+8801712345678' }]]);
});

it('says "not found" and no reason', () => {
    renderKit(<HelpAPatient {...steps['not found']!} />);

    expect(screen.getByText('Not found')).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/lock|closed|account/i);
});

it('shows the first letters, and asks for the code before any name', async () => {
    renderKit(<HelpAPatient {...steps.found!} />);
    expect(screen.getByText('Found: R. B.')).toBeInTheDocument();

    await userEvent.click(
        screen.getByRole('button', { name: 'Send the code to the patient' }),
    );

    expect(sent()).toEqual([['/hw/sessions', {}]]);
});

it('sends the code that was read out', async () => {
    renderKit(<HelpAPatient {...steps.code!} />);
    await userEvent.type(screen.getByRole('textbox'), '123456');
    await userEvent.click(
        screen.getByRole('button', { name: 'Start helping' }),
    );

    expect(sent()).toEqual([['/hw/sessions/verify', { code: '123456' }]]);
});

it('asks for whom it is, and ends an open session', async () => {
    const page = renderKit(<HelpAPatient {...steps.pick!} />);
    await userEvent.click(screen.getByRole('button', { name: 'Tuni (child)' }));
    page.unmount();
    post.mockImplementation(() => undefined);
    renderKit(<HelpAPatient {...steps.open!} />);
    await userEvent.click(
        screen.getByRole('button', { name: 'End the help for Karim Uddin' }),
    );

    expect(sent()).toEqual([
        ['/hw/sessions/person', { person: 'p2' }],
        ['/hw/sessions/s1/end', {}],
    ]);
});

describe('a patient who is registered', () => {
    it('is typed in on the number that was looked up, which is not sent again', async () => {
        renderKit(<HelpAPatient {...steps['not found, may register']!} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Register this patient' }),
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Send the code to the patient',
            }),
        );
        expect(sent()).toEqual([]);

        await userEvent.type(
            screen.getByRole('textbox', { name: /Full name/ }),
            'Amena Khatun',
        );
        await userEvent.type(
            screen.getByRole('textbox', { name: /Date of birth|Birth date/ }),
            '01/05/1950',
        );
        await userEvent.click(screen.getByRole('radio', { name: 'Female' }));
        await userEvent.selectOptions(
            screen.getByRole('combobox', { name: /District/ }),
            'd1',
        );
        await userEvent.selectOptions(
            screen.getByRole('combobox', { name: /Upazila/ }),
            'u1',
        );
        await userEvent.click(screen.getByRole('radio', { name: 'বাংলা' }));
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Send the code to the patient',
            }),
        );

        expect(sent()).toEqual([
            [
                '/hw/patients',
                {
                    name: 'Amena Khatun',
                    birth_date: '01/05/1950',
                    sex: 'female',
                    upazila_id: 'u1',
                    preferred_language: 'bn',
                },
            ],
        ]);
    });

    it('is not offered to somebody who may only look up', () => {
        renderKit(<HelpAPatient {...steps['not found']!} />);

        expect(
            screen.queryByRole('button', { name: 'Register this patient' }),
        ).toBeNull();
    });

    it('sees what was typed and both texts, and nothing is ticked before they tick', async () => {
        renderKit(<HelpAPatient {...agree} />);
        expect(screen.getByText('Amena Khatun')).toBeInTheDocument();
        for (const box of screen.getAllByRole('checkbox')) {
            expect(box).not.toBeChecked();
        }

        await userEvent.type(
            screen.getByRole('textbox', { name: /Code/ }),
            '123456',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Register and start helping' }),
        );
        expect(sent()).toEqual([]);

        await userEvent.click(screen.getAllByRole('checkbox')[0]!);
        await userEvent.click(
            screen.getByRole('button', { name: 'Register and start helping' }),
        );
        expect(sent()).toEqual([
            [
                '/hw/patients/verify',
                {
                    code: '123456',
                    ticks: { signup_required: true, signup_optional: false },
                    versions: { signup_required: 3, signup_optional: 3 },
                    shownLocale: 'bn',
                },
            ],
        ]);
    });

    it('can have a wrong letter put right before they agree', async () => {
        renderKit(<HelpAPatient {...agree} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Change what was typed' }),
        );

        expect(screen.getByRole('textbox', { name: /Full name/ })).toHaveValue(
            'Amena Khatun',
        );
    });

    it('joins the family of the holder, who says who they are', async () => {
        renderKit(<HelpAPatient {...steps['family of a grown-up']!} />);
        expect(screen.getByText(/belongs to Karim Uddin/)).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: 'Add and start helping' }),
        );
        expect(sent()).toEqual([]);

        await userEvent.selectOptions(screen.getByRole('combobox'), 'mother');
        await userEvent.click(screen.getByRole('checkbox'));
        await userEvent.click(
            screen.getByRole('button', { name: 'Add and start helping' }),
        );
        expect(sent()).toEqual([
            [
                '/hw/patients/family',
                {
                    relationship: 'mother',
                    declaration: true,
                    versions: { dependant_permission: 3 },
                },
            ],
        ]);
    });
});

it('lists the ended sessions with first letters, how they ended and a way to the older ones', () => {
    renderKit(<HelpAPatient {...steps.ended!} />);

    expect(screen.getByText('K. U.')).toBeInTheDocument();
    expect(screen.getByText(/The patient ended it/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Older' })).toHaveAttribute(
        'href',
        '/hw?page=2',
    );
    expect(screen.queryByRole('link', { name: 'Newer' })).toBeNull();
});
