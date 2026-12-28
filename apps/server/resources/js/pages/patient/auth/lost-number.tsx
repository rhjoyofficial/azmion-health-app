// PA-98 "I lost my old number" (guest page, plan-WP-08 decision 37): three steps on one page.
// 1. The NEW number the person holds now, and 2. the 6-digit code sent to it (the page's own two
// code routes; the server sets the purpose and keeps the single-use ticket in its session).
// 3. The form: the old number, name, birth date and ONE photo of the NID or birth certificate,
// JPEG or PNG only, reduced in the browser first and sent with the form as multipart.
// The answer is one sentence for everyone, whether or not the old number has an account.
// The typed new number lives in this component only, for the code check and "Resend code": it is
// never put in a store, a URL or the title. After a reload it is gone, and the page asks again.
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button, buttonVariants } from '@/kit/actions/button';
import {
    AuthFrame,
    CodeStep,
    DevMessagesHint,
    ProblemAlert,
    problemText,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FileUpload } from '@/kit/forms/file-upload';
import { FormField } from '@/kit/forms/form-field';
import { isoToDisplay } from '@/kit/forms/parse';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Stepper } from '@/kit/forms/stepper';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { LostNumberPageProps } from '@/types/accounts-pages';

type EvidenceKind = LostNumberPageProps['evidenceKinds'][number];

const stepNumber = { number: 1, code: 2, form: 3, done: 3 } as const;
const emptyPhone: FieldResult<string> = { value: null, text: '' };
/** The fields of step 3, as the server names them. */
const DETAIL_FIELDS = [
    'old_phone',
    'name',
    'birth_date',
    'evidence_kind',
    'evidence',
];
const PHOTO_TYPES = ['image/jpeg', 'image/png'];

/** The masked number, always left to right. */
function Masked({ phone }: { phone: string | null }) {
    return (
        <span dir="ltr" className="text-body-strong text-text-primary">
            {phone}
        </span>
    );
}

/** Step 1: the NEW number. The typed text lives here, so a keystroke redraws this form only. */
function NumberForm({
    error,
    busy,
    onSubmit,
}: {
    error?: string;
    busy: boolean;
    onSubmit: (phone: string) => void;
}) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<FieldResult<string>>(emptyPhone);
    const [clientError, setClientError] = useState<string>();

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();

                if (phone.value === null) {
                    setClientError(
                        phone.error ?? t('auth_errors.phone_invalid'),
                    );

                    return;
                }

                setClientError(undefined);
                onSubmit(phone.value);
            }}
        >
            <FormField
                id="phone"
                label={t('accounts.lost_number.new_phone')}
                hint={t('accounts.lost_number.new_phone_hint')}
                error={clientError ?? error}
                required
            >
                {(control) => (
                    <PhoneInput
                        {...control}
                        onValueChange={(result) => {
                            setPhone(result);
                            setClientError(undefined);
                        }}
                    />
                )}
            </FormField>
            <LimitLine sending={busy} />
            <Button type="submit" block loading={busy}>
                {t('auth.send_code')}
            </Button>
        </form>
    );
}

/** What step 3 sends: multipart, the photo with the form. */
type Details = {
    old_phone: string;
    name: string;
    birth_date: string;
    evidence_kind: EvidenceKind;
    evidence: File;
};

/**
 * Step 3: the old number, name, birth date and one photo. The typed values live here (a keystroke
 * redraws this form only); what is missing goes up to the page's error summary on submit.
 */
function DetailsForm({
    newPhoneMasked,
    evidenceKinds,
    maxUploadMb,
    errors,
    busy,
    onInvalid,
    onPhotoAdded,
    onSubmit,
}: {
    newPhoneMasked: string | null;
    evidenceKinds: EvidenceKind[];
    maxUploadMb: number;
    /** Server and client messages by field name. */
    errors: FieldErrors;
    busy: boolean;
    onInvalid: (found: FieldErrors) => void;
    /** A photo was added: "add a photo" is no longer missing. */
    onPhotoAdded: () => void;
    onSubmit: (details: Details) => void;
}) {
    const { t } = useI18n();
    const [oldPhone, setOldPhone] = useState<FieldResult<string>>(emptyPhone);
    const [name, setName] = useState('');
    const [birth, setBirth] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    const [kind, setKind] = useState<EvidenceKind | undefined>(
        evidenceKinds.length === 1 ? evidenceKinds[0] : undefined,
    );
    const [photo, setPhoto] = useState<File | null>(null);

    const check = (): FieldErrors => {
        const found: FieldErrors = {};

        if (oldPhone.value === null) {
            found.old_phone = oldPhone.error ?? t('auth_errors.phone_invalid');
        }

        if (name.trim() === '') {
            found.name = t('accounts.lost_number.name_required');
        }

        if (birth.value === null) {
            found.birth_date =
                birth.error ?? t('accounts.lost_number.birth_required');
        }

        if (!kind) {
            found.evidence_kind = t('accounts.lost_number.kind_required');
        }

        if (!photo) {
            found.evidence = t('accounts.lost_number.photo_required');
        }

        return found;
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                const found = check();
                onInvalid(found);

                if (
                    Object.keys(found).length > 0 ||
                    !oldPhone.value ||
                    !birth.value ||
                    !kind ||
                    !photo
                ) {
                    return;
                }

                onSubmit({
                    old_phone: oldPhone.value,
                    name: name.trim(),
                    birth_date: isoToDisplay(birth.value),
                    evidence_kind: kind,
                    evidence: photo,
                });
            }}
        >
            <p className="text-body text-text-secondary">
                {t('accounts.lost_number.for_number')}{' '}
                <Masked phone={newPhoneMasked} />
            </p>
            <FormField
                id="old_phone"
                label={t('accounts.lost_number.old_phone')}
                hint={t('accounts.lost_number.old_phone_hint')}
                error={errors.old_phone}
                required
            >
                {(control) => (
                    <PhoneInput {...control} onValueChange={setOldPhone} />
                )}
            </FormField>
            <FormField
                id="name"
                label={t('accounts.lost_number.name')}
                hint={t('accounts.lost_number.name_hint')}
                error={errors.name}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        autoComplete="name"
                        maxLength={100}
                        value={name}
                        onChange={(event) => setName(event.target.value)}
                    />
                )}
            </FormField>
            <FormField
                id="birth_date"
                label={t('accounts.lost_number.birth_date')}
                hint={t('accounts.lost_number.birth_hint')}
                error={errors.birth_date}
                required
            >
                {(control) => (
                    <DateInput {...control} onValueChange={setBirth} />
                )}
            </FormField>
            <div id="evidence_kind" tabIndex={-1}>
                <RadioGroup<EvidenceKind>
                    label={t('accounts.lost_number.kind')}
                    required
                    error={errors.evidence_kind}
                    value={kind}
                    onChange={setKind}
                    options={evidenceKinds.map((value) => ({
                        value,
                        label: t(`accounts.lost_number.kind.${value}`),
                    }))}
                />
            </div>
            <div id="evidence" tabIndex={-1} className="flex flex-col gap-1.5">
                <FileUpload
                    label={t('accounts.lost_number.photo')}
                    hint={t('accounts.lost_number.photo_hint', {
                        mb: maxUploadMb,
                    })}
                    accept={PHOTO_TYPES}
                    maxBytes={maxUploadMb * 1024 * 1024}
                    error={errors.evidence}
                    disabled={busy}
                    // Nothing is sent here: the photo waits in this page and goes with the form.
                    upload={() => Promise.resolve()}
                    onUploaded={(file) => {
                        setPhoto(file);
                        onPhotoAdded();
                    }}
                    onRemove={() => setPhoto(null)}
                />
                {photo ? (
                    <p
                        role="status"
                        className="text-caption-regular text-text-secondary"
                    >
                        {t('accounts.lost_number.photo_ready')}
                    </p>
                ) : null}
            </div>
            <Alert tone="info" title={t('accounts.lost_number.what_next')} />
            <LimitLine sending={busy} />
            <Button type="submit" block loading={busy}>
                {t('accounts.lost_number.submit')}
            </Button>
        </form>
    );
}

export default function LostNumber(props: LostNumberPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const { step, actions } = props;
    // The new number as sent on step 1, kept for the code check of step 2 (never stored).
    const [sentTo, setSentTo] = useState<string | null>(null);
    // What the form of step 3 found missing on its last submit.
    const [missing, setMissing] = useState<FieldErrors>({});
    // The whole-form refusal has its own alert; the summary lists the fields.
    const { form: refusal, ...fieldErrors } = errors;
    const shown: FieldErrors = { ...fieldErrors, ...missing };
    const title = t('accounts.lost_number.title');
    // A wrong code is shown at the boxes; its alert stays for screen readers only (as WP-07's
    // sign-in page does), so the words are still read out when the page comes back.
    const codeProblem =
        step === 'code' && props.problem?.code === 'code_invalid'
            ? problemText(t, props.problem, { showTries: true })
            : undefined;

    return (
        <>
            <Head title={title} />
            <AuthFrame
                surface="patient_web"
                title={title}
                description={
                    step === 'number'
                        ? t('accounts.lost_number.intro')
                        : step === 'form'
                          ? t('accounts.lost_number.form_intro')
                          : undefined
                }
            >
                {step === 'done' ? null : (
                    <Stepper
                        label={title}
                        steps={[
                            t('accounts.lost_number.step_number'),
                            t('accounts.lost_number.step_code'),
                            t('accounts.lost_number.step_details'),
                        ]}
                        current={stepNumber[step]}
                    />
                )}
                <ProblemAlert
                    problem={props.problem}
                    surface="patient_web"
                    className={codeProblem ? 'sr-only' : undefined}
                />
                {refusal ? (
                    <Alert tone="danger" announce title={refusal} />
                ) : null}
                {step === 'done' ? null : (
                    <ErrorSummary
                        errors={shown}
                        focusKey={submits}
                        fieldIds={
                            step === 'form'
                                ? {}
                                : Object.fromEntries(
                                      DETAIL_FIELDS.map((field) => [
                                          field,
                                          null,
                                      ]),
                                  )
                        }
                    />
                )}
                {/* A refusal of step 3 spends the checked number, so the server starts over at step 1:
                    the page says why it is back (the fields it names are not here to link to). A
                    refusal of the whole form comes from step 3 too: the new number has an account. */}
                {step === 'number' &&
                (refusal || DETAIL_FIELDS.some((field) => errors[field])) ? (
                    <Alert
                        tone="info"
                        title={t('accounts.lost_number.start_again')}
                    />
                ) : null}
                {/* Always in the page, so a screen reader hears it change (as WP-07's code pages). */}
                <p
                    role="status"
                    aria-live="polite"
                    className={cn(
                        'text-body text-text-secondary',
                        step !== 'code' && 'sr-only',
                    )}
                >
                    {step === 'code' ? (
                        <>
                            {t('accounts.lost_number.code_sent')}{' '}
                            <Masked phone={props.newPhoneMasked} />
                        </>
                    ) : null}
                </p>
                {step === 'number' ? (
                    <NumberForm
                        error={shown.phone}
                        busy={busy}
                        onSubmit={(phone) => {
                            setSentTo(phone);
                            submit(actions.sendCode, { phone });
                        }}
                    />
                ) : null}
                {step === 'code' && sentTo !== null ? (
                    <>
                        <CodeStep
                            codeLength={props.codeLength}
                            resendAfterSeconds={props.resendAfterSeconds}
                            manyAsk={props.manyAskForCodes}
                            error={shown.code ?? codeProblem}
                            busy={busy}
                            onVerify={(code) =>
                                submit(actions.verifyCode, {
                                    phone: sentTo,
                                    code,
                                })
                            }
                            onResend={() =>
                                submit(actions.sendCode, { phone: sentTo })
                            }
                            onChangeNumber={() => submit(actions.changeNumber)}
                        />
                        <LimitLine sending={busy} />
                        <DevMessagesHint url={props.devMessagesUrl} />
                    </>
                ) : null}
                {step === 'code' && sentTo === null ? (
                    // The page was opened again (a reload): the typed number is gone on purpose.
                    <>
                        <Alert
                            tone="info"
                            title={t('accounts.lost_number.retype')}
                        />
                        <LimitLine sending={busy} />
                        <Button
                            block
                            loading={busy}
                            onClick={() => submit(actions.changeNumber)}
                        >
                            {t('auth.change_number')}
                        </Button>
                    </>
                ) : null}
                {step === 'form' ? (
                    <DetailsForm
                        newPhoneMasked={props.newPhoneMasked}
                        evidenceKinds={props.evidenceKinds}
                        maxUploadMb={props.maxUploadMb}
                        errors={shown}
                        busy={busy}
                        onInvalid={setMissing}
                        onPhotoAdded={() =>
                            setMissing((all) =>
                                all.evidence === undefined
                                    ? all
                                    : { ...all, evidence: undefined },
                            )
                        }
                        onSubmit={(details) =>
                            // The photo goes with the form: one multipart request.
                            submit(actions.submit, details, {
                                forceFormData: true,
                            })
                        }
                    />
                ) : null}
                {step === 'done' ? (
                    <>
                        <Alert
                            tone="success"
                            announce
                            title={t('accounts.lost_number.done')}
                        >
                            <p>{t('accounts.lost_number.done_wait')}</p>
                            <p>{t('accounts.lost_number.done_next')}</p>
                        </Alert>
                        {/* Nobody is told whether the old number has an account, so a mistyped number
                            gets no call: the page says what to do then. */}
                        <div className="flex flex-col gap-2 text-body text-text-primary">
                            <p>{t('accounts.lost_number.done_silence')}</p>
                            <p>{t('accounts.lost_number.done_pin')}</p>
                        </div>
                        <Link
                            href={actions.signIn}
                            className={buttonVariants({
                                variant: 'secondary',
                                block: true,
                            })}
                        >
                            {t('auth.sign_in')}
                        </Link>
                    </>
                ) : null}
            </AuthFrame>
        </>
    );
}
