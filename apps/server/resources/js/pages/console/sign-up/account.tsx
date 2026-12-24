// The account of a new applicant (plan-WP-11 decision 6): what the application cannot be without
// (name, sex, languages, BMDC number) and the PIN twice. The server checks every field again; after
// it the browser is signed in and stands in the application.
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
import { LanguageChoice } from '@/kit/doctors/own-parts';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { SignUpAccountPageProps } from '@/types/doctors-pages';

type Sex = SignUpAccountPageProps['sexes'][number];

export default function SignUpAccount(props: SignUpAccountPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [name, setName] = useState('');
    const [sex, setSex] = useState<Sex>();
    const [languages, setLanguages] = useState<string[]>([]);
    const [bmdc, setBmdc] = useState('');
    const [pin, setPin] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const shown = { ...errors, ...clientErrors };

    const validate = (): FieldErrors => {
        const found: FieldErrors = {};

        if (name.trim() === '') {
            found.name = t('auth.signup.name_required');
        }

        if (bmdc.trim() === '') {
            found.bmdc_number = t('doctors.problem.bmdc_not_valid');
        }

        if (!sex) {
            found.sex = t('auth.signup.choose_one');
        }

        if (languages.length === 0) {
            found.languages = t('doctors.problem.languages_wrong');
        }

        return { ...found, ...checkPinPair(t, pin, confirmation) };
    };

    return (
        <>
            <Head title={t('doctors.signup.account_title')} />
            <AuthFrame
                surface="console"
                title={t('doctors.signup.account_title')}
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
                <ProblemAlert problem={props.problem} surface="console" />
                <ErrorSummary errors={shown} focusKey={submits} />
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const found = validate();
                        setClientErrors(found);

                        if (Object.keys(found).length > 0) {
                            return;
                        }

                        submit(props.actions.submit, {
                            name: name.trim(),
                            sex,
                            languages,
                            bmdc_number: bmdc.trim(),
                            pin,
                            pin_confirmation: confirmation,
                        });
                    }}
                >
                    <FormField
                        id="name"
                        label={t('doctors.profile.name')}
                        hint={t('doctors.profile.name_hint')}
                        error={shown.name}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoComplete="name"
                                maxLength={120}
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        id="bmdc_number"
                        label={t('doctors.profile.bmdc')}
                        hint={t('doctors.profile.bmdc_hint')}
                        error={shown.bmdc_number}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoComplete="off"
                                maxLength={40}
                                value={bmdc}
                                onChange={(event) =>
                                    setBmdc(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <div id="sex">
                        <RadioGroup
                            label={t('doctors.profile.sex')}
                            required
                            error={shown.sex}
                            value={sex}
                            onChange={setSex}
                            orientation="horizontal"
                            options={props.sexes.map((value) => ({
                                value,
                                label: t(`doctors.sex.${value}`),
                            }))}
                        />
                    </div>
                    <LanguageChoice
                        choices={props.languages}
                        value={languages}
                        onChange={setLanguages}
                        error={shown.languages}
                    />
                    <PinPairFields
                        pin={pin}
                        confirmation={confirmation}
                        onPinChange={setPin}
                        onConfirmationChange={setConfirmation}
                        errors={shown}
                    />
                    <Button type="submit" block loading={busy}>
                        {t('auth.create_account')}
                    </Button>
                </form>
                <Button
                    variant="secondary"
                    block
                    disabled={busy}
                    onClick={() => submit(props.actions.cancel)}
                >
                    {t('doctors.signup.cancel')}
                </Button>
            </AuthFrame>
        </>
    );
}
