// The profile fields of one person (plan-WP-08 decision 5): name, birth date, sex, district and
// upazila, language, blood group. One piece for the own profile, a managed person and a new
// dependant. Only the fields the viewer may edit are shown and sent (decision 48); the birth date
// goes out as DD/MM/YYYY and the server checks every field again.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { createTranslator } from '@/kit/i18n/i18n';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AreaChoices } from '@/types/accounts-pages';
import {
    PersonFields,
    checkPersonDraft,
    draftOfPerson,
    emptyPersonDraft,
    fieldsOf,
    personPayload,
    youngerThan,
} from './person-fields';
import type { PersonDraft, PersonFieldKey } from './person-fields';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const areas: AreaChoices = {
    districts: [
        { id: 'd1', name: 'Barguna' },
        { id: 'd2', name: 'Dhaka' },
    ],
    upazilas: [
        { id: 'u1', districtId: 'd1', name: 'Amtali' },
        { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
        { id: 'u3', districtId: 'd2', name: 'Savar' },
    ],
};

const every: PersonFieldKey[] = [
    'name',
    'birth_date',
    'sex',
    'upazila_id',
    'preferred_language',
    'blood_group',
];

const rahima = {
    name: 'Rahima Begum',
    birthDate: '1980-03-09',
    sex: 'female',
    upazilaId: 'u2',
    preferredLanguage: 'bn',
    bloodGroup: 'O+',
} as const;

const t = createTranslator('en', messagesFor('en'), 'latin', 'lakh');

function Harness({
    start,
    fields = every,
    errors = {},
}: {
    start: PersonDraft;
    fields?: PersonFieldKey[];
    errors?: Record<string, string | undefined>;
}) {
    const [draft, setDraft] = useState(start);

    return (
        <form>
            <PersonFields
                draft={draft}
                onChange={setDraft}
                fields={fields}
                areas={areas}
                languages={['bn', 'en']}
                errors={errors}
            />
            <output data-testid="payload">
                {JSON.stringify(personPayload(draft, fields))}
            </output>
        </form>
    );
}

useLooks();

describe.each(looks)('PersonFields, %s, %s', (locale, theme) => {
    it('has no axe violation, filled and with errors', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <Harness
                    start={draftOfPerson(rahima, areas)}
                    errors={{ name: 'Type the name.', sex: 'Choose one.' }}
                />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('PersonFields', () => {
    it('shows the saved values, the district found from the upazila', () => {
        renderKit(<Harness start={draftOfPerson(rahima, areas)} />);

        expect(screen.getByLabelText(/Full name/)).toHaveValue('Rahima Begum');
        expect(screen.getByLabelText(/Date of birth/)).toHaveValue(
            '09/03/1980',
        );
        expect(screen.getByRole('radio', { name: 'Female' })).toBeChecked();
        expect(screen.getByLabelText(/District/)).toHaveValue('d1');
        expect(screen.getByLabelText(/Upazila/)).toHaveValue('u2');
        expect(screen.getByRole('radio', { name: 'বাংলা' })).toBeChecked();
        expect(screen.getByLabelText(/Blood group/)).toHaveValue('O+');
    });

    it('sends exactly the fields given, the birth date as DD/MM/YYYY', () => {
        renderKit(<Harness start={draftOfPerson(rahima, areas)} />);

        expect(
            JSON.parse(screen.getByTestId('payload').textContent ?? ''),
        ).toEqual({
            name: 'Rahima Begum',
            birth_date: '09/03/1980',
            sex: 'female',
            upazila_id: 'u2',
            preferred_language: 'bn',
            blood_group: 'O+',
        });
    });

    it('shows and sends only the fields the viewer may edit', () => {
        renderKit(
            <Harness
                start={draftOfPerson(rahima, areas)}
                fields={['preferred_language', 'upazila_id']}
            />,
        );

        expect(screen.queryByLabelText(/Full name/)).toBeNull();
        expect(screen.queryByLabelText(/Date of birth/)).toBeNull();
        expect(screen.queryByLabelText(/Blood group/)).toBeNull();
        expect(
            JSON.parse(screen.getByTestId('payload').textContent ?? ''),
        ).toEqual({ upazila_id: 'u2', preferred_language: 'bn' });
    });

    it('lists only the upazilas of the chosen district and clears the old one', async () => {
        const user = userEvent.setup();
        renderKit(<Harness start={draftOfPerson(rahima, areas)} />);

        await user.selectOptions(screen.getByLabelText(/District/), 'd2');

        const upazila = screen.getByLabelText(/Upazila/);

        expect(upazila).toHaveValue('');
        expect(
            Array.from(upazila.querySelectorAll('option'))
                .filter((option) => !option.disabled)
                .map((option) => option.textContent),
        ).toEqual(['Savar']);
    });

    it('keeps the upazila closed until a district is chosen', () => {
        renderKit(<Harness start={emptyPersonDraft(['bn', 'en'])} />);

        expect(screen.getByLabelText(/Upazila/)).toBeDisabled();
        expect(screen.getByText('Choose the district first.')).toBeVisible();
    });

    it('sends an empty blood group as null and trims the name', async () => {
        const user = userEvent.setup();
        renderKit(
            <Harness
                start={draftOfPerson({ ...rahima, bloodGroup: null }, areas)}
            />,
        );

        await user.type(screen.getByLabelText(/Full name/), '  ');

        const payload = JSON.parse(
            screen.getByTestId('payload').textContent ?? '',
        );

        expect(payload.blood_group).toBeNull();
        expect(payload.name).toBe('Rahima Begum');
    });

    it('shows each field error under its field', () => {
        renderKit(
            <Harness
                start={emptyPersonDraft(['bn', 'en'])}
                errors={{
                    name: 'Type the name.',
                    birth_date: 'Type the date of birth.',
                    upazila_id: 'Choose one.',
                }}
            />,
        );

        expect(screen.getByLabelText(/Full name/)).toHaveAccessibleDescription(
            /Type the name\./,
        );
        expect(screen.getByText('Type the date of birth.')).toBeVisible();
        expect(screen.getByLabelText(/Upazila/)).toBeInvalid();
    });
});

describe('draftOfPerson and fieldsOf', () => {
    it('starts a person with sex unknown with no sex chosen', () => {
        expect(
            draftOfPerson({ ...rahima, sex: 'unknown' }, areas).sex,
        ).toBeUndefined();
    });

    it('starts without area when the reader gets no area', () => {
        const draft = draftOfPerson({ name: 'Farid', sex: 'male' }, null);

        expect(draft.district).toBe('');
        expect(draft.upazila).toBe('');
        expect(draft.birth.value).toBeNull();
    });

    it('maps the editable list of decision 48 to the form fields', () => {
        expect(
            fieldsOf([
                'display_name',
                'birth_date',
                'sex',
                'preferred_language',
                'upazila_id',
                'blood_group',
                'allergies',
                'nid',
            ]),
        ).toEqual(every);
        expect(fieldsOf(['preferred_language', 'upazila_id'])).toEqual([
            'upazila_id',
            'preferred_language',
        ]);
    });
});

describe('checkPersonDraft', () => {
    it('finds nothing wrong with a full person', () => {
        expect(
            checkPersonDraft(t, draftOfPerson(rahima, areas), every),
        ).toEqual({});
    });

    it('asks for every required field shown, and never for the blood group', () => {
        expect(checkPersonDraft(t, emptyPersonDraft([]), every)).toEqual({
            name: 'Type the name.',
            birth_date: 'Type the date of birth.',
            sex: 'Choose one.',
            upazila_id: 'Choose one.',
            preferred_language: 'Choose one.',
        });
    });

    it('checks only the fields shown', () => {
        expect(
            checkPersonDraft(t, emptyPersonDraft([]), ['blood_group']),
        ).toEqual({});
    });

    it('refuses an own birth date under the own-account age, in the server words', () => {
        const today = new Date();
        const young = `${today.getFullYear() - 10}-01-01`;
        const draft = {
            ...draftOfPerson(rahima, areas),
            birth: { value: young, text: `01/01/${today.getFullYear() - 10}` },
        };

        expect(
            checkPersonDraft(t, draft, every, { ownAccountAge: 16 }).birth_date,
        ).toBe(
            'You must be at least 16 years old. A parent or guardian can add you as a family member.',
        );
        expect(checkPersonDraft(t, draft, every).birth_date).toBeUndefined();
    });
});

describe('youngerThan', () => {
    it('is the rule of the server: born after this day that many years ago', () => {
        const today = new Date();
        const iso = (years: number, addDays: number) => {
            const day = new Date(
                today.getFullYear() - years,
                today.getMonth(),
                today.getDate() + addDays,
            );

            return [
                String(day.getFullYear()).padStart(4, '0'),
                String(day.getMonth() + 1).padStart(2, '0'),
                String(day.getDate()).padStart(2, '0'),
            ].join('-');
        };

        expect(youngerThan(iso(16, 0), 16)).toBe(false);
        expect(youngerThan(iso(16, 1), 16)).toBe(true);
        expect(youngerThan(iso(16, -1), 16)).toBe(false);
    });
});
