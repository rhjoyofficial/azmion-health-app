// The profile fields of one person (plan-WP-08 decision 5): name, birth date, sex, district and
// upazila, language, blood group. One piece for the own profile, a managed person and a new
// dependant. The page says which fields the viewer may edit (decision 48): only those are shown,
// checked and sent, because the server refuses the whole save for one field too many. The birth
// date goes out as typed, DD/MM/YYYY; the server checks every field again and decides.
import { useCallback, useState } from 'react';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { isoToDisplay } from '@/kit/forms/parse';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import type {
    AreaChoices,
    BloodGroup,
    ProfileField,
    Sex,
} from '@/types/accounts-pages';

/** The fields of this form, by the name the server takes them under. */
export type PersonFieldKey =
    | 'name'
    | 'birth_date'
    | 'sex'
    | 'upazila_id'
    | 'preferred_language'
    | 'blood_group';

const order: PersonFieldKey[] = [
    'name',
    'birth_date',
    'sex',
    'upazila_id',
    'preferred_language',
    'blood_group',
];

const bloodGroups: BloodGroup[] = [
    'A+',
    'A-',
    'B+',
    'B-',
    'AB+',
    'AB-',
    'O+',
    'O-',
];

type Language = 'bn' | 'en';
type KnownSex = Exclude<Sex, 'unknown'>;

/** What is in the form right now. */
export type PersonDraft = {
    name: string;
    birth: FieldResult<string>;
    sex: KnownSex | undefined;
    district: string;
    upazila: string;
    language: Language | undefined;
    bloodGroup: BloodGroup | '';
};

export type PersonErrors = Record<string, string | undefined>;

/** The form fields among the fields the viewer may edit (decision 48), in the order shown. */
export function fieldsOf(editable: ProfileField[]): PersonFieldKey[] {
    const names: Partial<Record<ProfileField, PersonFieldKey>> = {
        display_name: 'name',
        birth_date: 'birth_date',
        sex: 'sex',
        upazila_id: 'upazila_id',
        preferred_language: 'preferred_language',
        blood_group: 'blood_group',
    };
    const allowed = editable.map((field) => names[field]);

    return order.filter((field) => allowed.includes(field));
}

/** An empty form (a new dependant); the first enabled language is chosen. */
export function emptyPersonDraft(languages: Language[]): PersonDraft {
    return {
        name: '',
        birth: { value: null, text: '' },
        sex: undefined,
        district: '',
        upazila: '',
        language: languages[0],
        bloodGroup: '',
    };
}

/** The form of a saved person; a field the reader does not get starts empty and is not shown. */
export function draftOfPerson(
    person: {
        name: string;
        sex: Sex;
        birthDate?: string;
        upazilaId?: string | null;
        preferredLanguage?: Language;
        bloodGroup?: BloodGroup | null;
    },
    areas: AreaChoices | null,
): PersonDraft {
    const upazila = areas?.upazilas.find(
        (item) => item.id === person.upazilaId,
    );

    return {
        name: person.name,
        birth: person.birthDate
            ? {
                  value: person.birthDate,
                  text: isoToDisplay(person.birthDate),
              }
            : { value: null, text: '' },
        sex: person.sex === 'unknown' ? undefined : person.sex,
        district: upazila?.districtId ?? '',
        upazila: upazila?.id ?? '',
        language: person.preferredLanguage,
        bloodGroup: person.bloodGroup ?? '',
    };
}

type SavedPerson = Parameters<typeof draftOfPerson>[0];

/**
 * The state of a profile form that is saved with the row version (decision 8). The values, the
 * birth date they started from and the version they came with are ONE snapshot, taken when the
 * form starts. Fresh props that arrive while the form keeps its state (another action on the
 * page, a step-up repeat) change nothing here: a save always sends the version its values came
 * with, so the server can refuse it as stale instead of overwriting what someone else saved in
 * between. `restart` takes a new snapshot; call it only after this form's own save succeeded
 * (from the props of the page that came back). After a stale save the page comes back without
 * kept state, so the form starts again by itself.
 */
export function usePersonForm(
    person: SavedPerson,
    areas: AreaChoices | null,
    version: string | null,
) {
    const [form, setForm] = useState(() => ({
        /** Counts the snapshots: the key of the form, so its boxes start again with it. */
        serial: 0,
        version,
        startBirthDate: person.birthDate,
        draft: draftOfPerson(person, areas),
    }));
    const setDraft = useCallback(
        (draft: PersonDraft) => setForm((now) => ({ ...now, draft })),
        [],
    );
    const restart = useCallback(
        (
            saved: SavedPerson,
            savedAreas: AreaChoices | null,
            savedVersion: string | null,
        ) =>
            setForm((now) => ({
                serial: now.serial + 1,
                version: savedVersion,
                startBirthDate: saved.birthDate,
                draft: draftOfPerson(saved, savedAreas),
            })),
        [],
    );

    return { ...form, setDraft, restart };
}

/**
 * True when someone born on `iso` (YYYY-MM-DD) is younger than `years` today: the rule of the
 * server (born after this day `years` ago), which checks again and decides.
 */
export function youngerThan(iso: string, years: number): boolean {
    const today = new Date();
    const cutoff = [
        String(today.getFullYear() - years).padStart(4, '0'),
        String(today.getMonth() + 1).padStart(2, '0'),
        String(today.getDate()).padStart(2, '0'),
    ].join('-');

    return iso > cutoff;
}

/** The client check of the fields shown; the blood group may stay empty. */
export function checkPersonDraft(
    t: Translate,
    draft: PersonDraft,
    fields: PersonFieldKey[],
    options: {
        /** The own profile only: a birth date younger than this is refused (decision 5). */
        ownAccountAge?: number;
    } = {},
): PersonErrors {
    const found: PersonErrors = {};
    const has = (field: PersonFieldKey) => fields.includes(field);

    if (has('name') && draft.name.trim() === '') {
        found.name = t('accounts.person.name_required');
    }

    if (has('birth_date')) {
        if (draft.birth.value === null) {
            found.birth_date =
                draft.birth.error ?? t('accounts.person.birth_required');
        } else if (
            options.ownAccountAge !== undefined &&
            youngerThan(draft.birth.value, options.ownAccountAge)
        ) {
            found.birth_date = t('auth_errors.too_young', {
                years: options.ownAccountAge,
            });
        }
    }

    if (has('sex') && !draft.sex) {
        found.sex = t('accounts.person.choose_one');
    }

    if (has('upazila_id') && draft.upazila === '') {
        found.upazila_id = t('accounts.person.choose_one');
    }

    if (has('preferred_language') && !draft.language) {
        found.preferred_language = t('accounts.person.choose_one');
    }

    return found;
}

/** What the server takes: exactly the fields shown, nothing else. */
export function personPayload(
    draft: PersonDraft,
    fields: PersonFieldKey[],
): Partial<Record<PersonFieldKey, string | null>> {
    const all: Record<PersonFieldKey, string | null> = {
        name: draft.name.trim(),
        birth_date: draft.birth.value ? isoToDisplay(draft.birth.value) : null,
        sex: draft.sex ?? null,
        upazila_id: draft.upazila === '' ? null : draft.upazila,
        preferred_language: draft.language ?? null,
        blood_group: draft.bloodGroup === '' ? null : draft.bloodGroup,
    };

    return Object.fromEntries(
        order
            .filter((field) => fields.includes(field))
            .map((field) => [field, all[field]]),
    );
}

/** Where the error summary jumps to for the two radio groups. */
export const personFieldIds = {
    sex: 'person-sex',
    preferred_language: 'person-language',
} as const;

export function PersonFields({
    draft,
    onChange,
    fields,
    areas,
    languages,
    errors = {},
    birthHint,
}: {
    draft: PersonDraft;
    onChange: (next: PersonDraft) => void;
    /** The fields shown and sent (`fieldsOf(editable)`, or all six for a new dependant). */
    fields: PersonFieldKey[];
    /** Null when the viewer may not edit the upazila. */
    areas: AreaChoices | null;
    languages: Language[];
    errors?: PersonErrors;
    /** Under the birth date; default "DD/MM/YYYY". */
    birthHint?: string;
}) {
    const { t } = useI18n();
    const has = (field: PersonFieldKey) => fields.includes(field);
    const set = (part: Partial<PersonDraft>) => onChange({ ...draft, ...part });
    const upazilas = (areas?.upazilas ?? []).filter(
        (item) => item.districtId === draft.district,
    );
    // Each language in its own words, whatever the page language.
    const languageWord: Record<Language, string> = {
        bn: 'বাংলা',
        en: 'English',
    };
    const sexes: KnownSex[] = ['female', 'male', 'other'];

    return (
        <>
            {has('name') ? (
                <FormField
                    id="name"
                    label={t('accounts.person.name')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            autoComplete="off"
                            maxLength={100}
                            value={draft.name}
                            onChange={(event) =>
                                set({ name: event.target.value })
                            }
                        />
                    )}
                </FormField>
            ) : null}
            {has('birth_date') ? (
                <FormField
                    id="birth_date"
                    label={t('accounts.person.birth_date')}
                    hint={birthHint ?? t('accounts.person.birth_hint')}
                    error={errors.birth_date}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            defaultValue={draft.birth.value}
                            onValueChange={(birth) => set({ birth })}
                        />
                    )}
                </FormField>
            ) : null}
            {has('sex') ? (
                <div id={personFieldIds.sex}>
                    <RadioGroup
                        label={t('accounts.person.sex')}
                        required
                        error={errors.sex}
                        value={draft.sex}
                        onChange={(sex) => set({ sex })}
                        orientation="horizontal"
                        options={sexes.map((value) => ({
                            value,
                            label: t(`accounts.person.sex_${value}`),
                        }))}
                    />
                </div>
            ) : null}
            {has('upazila_id') && areas ? (
                <>
                    <FormField
                        id="district_id"
                        label={t('accounts.person.district')}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={draft.district}
                                onChange={(event) =>
                                    set({
                                        district: event.target.value,
                                        upazila: '',
                                    })
                                }
                                options={areas.districts.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                }))}
                            />
                        )}
                    </FormField>
                    <FormField
                        id="upazila_id"
                        label={t('accounts.person.upazila')}
                        hint={
                            draft.district === ''
                                ? t('accounts.person.upazila_hint')
                                : undefined
                        }
                        error={errors.upazila_id}
                        required
                        disabled={draft.district === ''}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={draft.upazila}
                                onChange={(event) =>
                                    set({ upazila: event.target.value })
                                }
                                options={upazilas.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                }))}
                            />
                        )}
                    </FormField>
                </>
            ) : null}
            {has('preferred_language') ? (
                <div id={personFieldIds.preferred_language}>
                    <RadioGroup
                        label={t('accounts.person.language')}
                        required
                        error={errors.preferred_language}
                        value={draft.language}
                        onChange={(language) => set({ language })}
                        orientation="horizontal"
                        options={languages.map((value) => ({
                            value,
                            label: languageWord[value],
                        }))}
                    />
                </div>
            ) : null}
            {has('blood_group') ? (
                <FormField
                    id="blood_group"
                    label={t('accounts.person.blood_group')}
                    error={errors.blood_group}
                    optional
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={draft.bloodGroup}
                            onChange={(event) =>
                                set({
                                    bloodGroup: event.target.value as
                                        | BloodGroup
                                        | '',
                                })
                            }
                            options={[
                                {
                                    value: '',
                                    label: t('accounts.person.blood_unknown'),
                                },
                                ...bloodGroups.map((value) => ({
                                    value,
                                    label: value,
                                })),
                            ]}
                        />
                    )}
                </FormField>
            ) : null}
        </>
    );
}
