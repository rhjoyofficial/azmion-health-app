// Sign-up details (plan-WP-07 decision 36, FR-ACC-01, FR-ACC-05): name, birth date (the person
// must be old enough for an own account, checked here too), sex, district and upazila, language
// and the PIN twice.
// The birth date is sent as typed, DD/MM/YYYY; the server checks every field again.
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    PinPairFields,
    ProblemAlert,
    checkPinPair,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { DateInput } from '@/kit/forms/date-input';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { isoToDisplay } from '@/kit/forms/parse';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { Stepper } from '@/kit/forms/stepper';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { SignUpDetailsPageProps } from '@/types/auth-pages';

type Sex = SignUpDetailsPageProps['sexes'][number];
type Language = SignUpDetailsPageProps['languages'][number];

/**
 * True when someone born on `iso` (YYYY-MM-DD) is younger than `years` today: the same rule as the
 * server's RegisterPatient (born after this day `years` ago), which checks again and decides.
 */
function youngerThan(iso: string, years: number): boolean {
    const today = new Date();
    const cutoff = [
        String(today.getFullYear() - years).padStart(4, '0'),
        String(today.getMonth() + 1).padStart(2, '0'),
        String(today.getDate()).padStart(2, '0'),
    ].join('-');

    return iso > cutoff;
}

export default function SignUpDetails(props: SignUpDetailsPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [name, setName] = useState('');
    const [birth, setBirth] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    const [sex, setSex] = useState<Sex>();
    const [district, setDistrict] = useState('');
    const [upazila, setUpazila] = useState('');
    const [language, setLanguage] = useState<Language | undefined>(
        props.languages[0],
    );
    const [pin, setPin] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [inviteCode, setInviteCode] = useState('');
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const shown = { ...errors, ...clientErrors };
    const upazilas = props.upazilas.filter(
        (item) => item.districtId === district,
    );
    const sexWord: Record<Sex, string> = {
        female: t('auth.signup.sex_female'),
        male: t('auth.signup.sex_male'),
        other: t('auth.signup.sex_other'),
    };
    // Each language in its own words, whatever the page language.
    const languageWord: Record<Language, string> = {
        bn: 'বাংলা',
        en: 'English',
    };

    const validate = (): FieldErrors => {
        const found: FieldErrors = {};

        if (name.trim() === '') {
            found.name = t('auth.signup.name_required');
        }

        if (birth.value === null) {
            found.birth_date = birth.error ?? t('auth.signup.birth_required');
        } else if (youngerThan(birth.value, props.ownAccountAge)) {
            found.birth_date = t('auth_errors.too_young', {
                years: props.ownAccountAge,
            });
        }

        if (!sex) {
            found.sex = t('auth.signup.choose_one');
        }

        if (district === '') {
            found.district_id = t('auth.signup.choose_one');
        }

        if (upazila === '') {
            found.upazila_id = t('auth.signup.choose_one');
        }

        if (!language) {
            found.language = t('auth.signup.choose_one');
        }

        return { ...found, ...checkPinPair(t, pin, confirmation) };
    };

    return (
        <>
            <Head title={t('auth.create_account')} />
            <AuthFrame
                surface="patient_web"
                title={t('auth.signup.details_title')}
                description={
                    <>
                        {t('auth.signup.for_number')}{' '}
                        <span
                            dir="ltr"
                            className="text-body-strong text-text-primary"
                        >
                            {props.phoneMasked}
                        </span>
                    </>
                }
            >
                <Stepper
                    label={t('auth.create_account')}
                    steps={[
                        t('auth.signup.step_phone'),
                        t('auth.signup.step_terms'),
                        t('auth.signup.step_details'),
                    ]}
                    current={3}
                />
                <ProblemAlert
                    problem={props.problem}
                    surface="patient_web"
                    values={{ years: props.ownAccountAge }}
                />
                <ErrorSummary
                    errors={shown}
                    focusKey={submits}
                    fieldIds={{ sex: 'sex', language: 'language' }}
                />
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const found = validate();
                        setClientErrors(found);

                        if (Object.keys(found).length > 0 || !birth.value) {
                            return;
                        }

                        submit(props.actions.submit, {
                            name: name.trim(),
                            birth_date: isoToDisplay(birth.value),
                            sex,
                            district_id: district,
                            upazila_id: upazila,
                            language,
                            pin,
                            pin_confirmation: confirmation,
                            ...(inviteCode.trim() === ''
                                ? {}
                                : { invite_code: inviteCode.trim() }),
                        });
                    }}
                >
                    <FormField
                        id="name"
                        label={t('auth.signup.name')}
                        error={shown.name}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoComplete="name"
                                maxLength={100}
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        id="birth_date"
                        label={t('auth.signup.birth_date')}
                        hint={t('auth.signup.birth_hint', {
                            years: props.ownAccountAge,
                        })}
                        error={shown.birth_date}
                        required
                    >
                        {(control) => (
                            <DateInput {...control} onValueChange={setBirth} />
                        )}
                    </FormField>
                    <div id="sex">
                        <RadioGroup
                            label={t('auth.signup.sex')}
                            required
                            error={shown.sex}
                            value={sex}
                            onChange={setSex}
                            orientation="horizontal"
                            options={props.sexes.map((value) => ({
                                value,
                                label: sexWord[value],
                            }))}
                        />
                    </div>
                    <FormField
                        id="district_id"
                        label={t('auth.signup.district')}
                        error={shown.district_id}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={district}
                                onChange={(event) => {
                                    setDistrict(event.target.value);
                                    setUpazila('');
                                }}
                                options={props.districts.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                }))}
                            />
                        )}
                    </FormField>
                    <FormField
                        id="upazila_id"
                        label={t('auth.signup.upazila')}
                        hint={
                            district === ''
                                ? t('auth.signup.upazila_hint')
                                : undefined
                        }
                        error={shown.upazila_id}
                        required
                        disabled={district === ''}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={upazila}
                                onChange={(event) =>
                                    setUpazila(event.target.value)
                                }
                                options={upazilas.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                }))}
                            />
                        )}
                    </FormField>
                    <div id="language">
                        <RadioGroup
                            label={t('auth.signup.language')}
                            required
                            error={shown.language}
                            value={language}
                            onChange={setLanguage}
                            orientation="horizontal"
                            options={props.languages.map((value) => ({
                                value,
                                label: languageWord[value],
                            }))}
                        />
                    </div>
                    <PinPairFields
                        pin={pin}
                        confirmation={confirmation}
                        onPinChange={setPin}
                        onConfirmationChange={setConfirmation}
                        errors={shown}
                    />
                    {props.takesInvites ? (
                        <FormField
                            id="invite_code"
                            label={t('auth.signup.invite_code')}
                            hint={t('auth.signup.invite_hint')}
                            error={shown.invite_code}
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    dir="ltr"
                                    autoComplete="off"
                                    autoCapitalize="characters"
                                    maxLength={40}
                                    value={inviteCode}
                                    onChange={(event) =>
                                        setInviteCode(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                    ) : null}
                    <Button type="submit" block loading={busy}>
                        {t('auth.create_account')}
                    </Button>
                </form>
                <Button
                    variant="secondary"
                    block
                    disabled={busy}
                    onClick={() => submit(props.actions.back)}
                >
                    {t('auth.back')}
                </Button>
            </AuthFrame>
        </>
    );
}
