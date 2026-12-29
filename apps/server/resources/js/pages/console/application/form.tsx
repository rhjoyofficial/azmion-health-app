// DC-02, the own application while it can be changed (plan-WP-11 decisions 4 to 18): five steps, each
// saved by itself, so nothing is lost when the phone is put away. The server checks every value and
// decides at the end what is missing; this page only says it early. Every step stays in the page, so
// what was typed and not saved is still there after a look at another step.
import { Head, Link } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { ConsentText, ConsentTick } from '@/kit/doctors/consent-text';
import {
    OwnCredentials,
    takesNextPicture,
} from '@/kit/doctors/own-credentials';
import {
    BioFields,
    LanguageChoice,
    OwnCard,
    useName,
    useOwnForm,
} from '@/kit/doctors/own-parts';
import {
    DocumentUpload,
    NextPicture,
    PhotoUpload,
} from '@/kit/doctors/own-upload';
import { WithdrawApplication } from '@/kit/doctors/withdraw-application';
import { Alert } from '@/kit/feedback/alert';
import { FailedNote } from '@/kit/feedback/failed';
import { Checkbox } from '@/kit/forms/checkbox';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FieldError, FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Stepper } from '@/kit/forms/stepper';
import { TextInput } from '@/kit/forms/text-input';
import { applyDigits, formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { ApplicationFormPageProps } from '@/types/doctors-pages';

const STEPS = [
    'about',
    'degrees',
    'specialities',
    'documents',
    'send',
] as const;

type StepProps = {
    page: ApplicationFormPageProps;
    onSaved: () => void;
    back?: ReactNode;
    focusKey: number;
};

function Actions({ children }: { children: ReactNode }) {
    return <div className="flex flex-wrap gap-3">{children}</div>;
}

/** Texts as the server compares them (PapersToCheckAgain): single spaces; of a number only letters and digits. */
const textKey = (text: string) => text.trim().replace(/\s+/g, ' ');
const numberKey = (number: string) =>
    applyDigits(number, 'latin')
        .toUpperCase()
        .replace(/[^A-Z0-9]/g, '');
const degreeKey = (degree: string, institute: string, year: string) =>
    [
        textKey(degree),
        textKey(institute),
        applyDigits(year.trim(), 'latin'),
    ].join('\n');

/** Before the save: the accepted documents that wait for a reviewer again after it. */
function CheckedAgain({
    page,
    ids,
}: {
    page: ApplicationFormPageProps;
    ids: string[];
}) {
    const { t } = useI18n();
    const nameOf = useName();
    const papers = page.credentials.filter((one) => ids.includes(one.id));

    return papers.length > 0 ? (
        <Alert tone="warning" title={t('doctors.recheck.title')} announce>
            <p>{t('doctors.recheck.text')}</p>
            <ul className="list-disc pl-5">
                {papers.map((one) => (
                    <li key={one.id}>{nameOf(one.typeName)}</li>
                ))}
            </ul>
        </Alert>
    ) : null;
}

function AboutStep({ page, onSaved, focusKey }: StepProps) {
    const { t } = useI18n();
    const { profile, choices, limits, actions } = page;
    const { busy, submits, errors, send } = useOwnForm();
    const [name, setName] = useState(profile.fullName);
    const [title, setTitle] = useState(profile.title ?? '');
    const [sex, setSex] = useState(profile.sex);
    const [languages, setLanguages] = useState(profile.languages);
    const [bmdc, setBmdc] = useState(profile.bmdcNumber);
    const [bios, setBios] = useState({
        bn: profile.bioBn ?? '',
        en: profile.bioEn ?? '',
    });
    const [phone, setPhone] = useState<FieldResult<string>>({
        value: profile.contactPhone,
        text: profile.contactPhone ?? '',
    });
    const checkedAgain = [
        ...(textKey(name) === textKey(profile.fullName)
            ? []
            : page.checkedAgain.name),
        ...(numberKey(bmdc) === numberKey(profile.bmdcNumber)
            ? []
            : page.checkedAgain.bmdcNumber),
    ];

    return (
        <OwnCard
            title={t('doctors.step.about')}
            description={t('doctors.step.about_text')}
            focusKey={focusKey}
        >
            <div className="flex flex-col gap-3">
                <h3 className="text-label text-text-primary">
                    {t('doctors.photo.title')}
                </h3>
                {page.photoUrl ? (
                    <img
                        src={page.photoUrl}
                        alt={t('doctors.photo.alt')}
                        className="size-24 rounded-lg object-cover"
                    />
                ) : null}
                <PhotoUpload
                    url={actions.uploadPhoto}
                    maxMb={limits.upload.pictureMaxMb}
                    label={t(
                        page.photoUrl
                            ? 'doctors.photo.change'
                            : 'doctors.photo.add',
                    )}
                />
            </div>
            <ErrorSummary errors={errors} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    send(
                        'put',
                        actions.saveProfile,
                        {
                            name: name.trim(),
                            title: title.trim(),
                            sex,
                            languages,
                            bio_bn: bios.bn.trim(),
                            bio_en: bios.en.trim(),
                            contact_phone: phone.value ?? phone.text,
                            bmdc_number: bmdc.trim(),
                        },
                        { onSaved },
                    );
                }}
            >
                <FormField
                    id="name"
                    label={t('doctors.profile.name')}
                    hint={t('doctors.profile.name_hint')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            autoComplete="name"
                            maxLength={120}
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    id="title"
                    label={t('doctors.profile.title')}
                    hint={t('doctors.profile.title_hint')}
                    error={errors.title}
                    optional
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={40}
                            value={title}
                            onChange={(event) => setTitle(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    id="bmdc_number"
                    label={t('doctors.profile.bmdc')}
                    hint={t('doctors.profile.bmdc_hint')}
                    error={errors.bmdc_number}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={40}
                            autoComplete="off"
                            value={bmdc}
                            onChange={(event) => setBmdc(event.target.value)}
                        />
                    )}
                </FormField>
                <div id="sex">
                    <RadioGroup
                        label={t('doctors.profile.sex')}
                        required
                        error={errors.sex}
                        value={sex}
                        onChange={setSex}
                        orientation="horizontal"
                        options={choices.sexes.map((value) => ({
                            value,
                            label: t(`doctors.sex.${value}`),
                        }))}
                    />
                </div>
                <LanguageChoice
                    choices={choices.languages}
                    value={languages}
                    onChange={setLanguages}
                    error={errors.languages}
                />
                <FormField
                    id="contact_phone"
                    label={t('doctors.profile.phone')}
                    hint={t('doctors.profile.phone_hint')}
                    error={errors.contact_phone}
                    optional
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            defaultValue={profile.contactPhone}
                            onValueChange={setPhone}
                        />
                    )}
                </FormField>
                <BioFields
                    value={bios}
                    onChange={setBios}
                    maxChars={limits.bioMaxChars}
                    errors={errors}
                />
                <CheckedAgain page={page} ids={checkedAgain} />
                <Actions>
                    <Button type="submit" loading={busy}>
                        {t('doctors.step.save_next')}
                    </Button>
                </Actions>
            </form>
        </OwnCard>
    );
}

type DegreeRow = {
    key: number;
    degree: string;
    institute: string;
    year: string;
};

function DegreesStep({ page, onSaved, back, focusKey }: StepProps) {
    const { t } = useI18n();
    const { busy, submits, errors, setErrors, send } = useOwnForm();
    const max = page.limits.maxQualifications;
    const [rows, setRows] = useState<DegreeRow[]>(() =>
        page.qualifications.length === 0
            ? [{ key: 0, degree: '', institute: '', year: '' }]
            : page.qualifications.map((row, key) => ({
                  key,
                  degree: row.degree,
                  institute: row.institute ?? '',
                  year: row.year === null ? '' : String(row.year),
              })),
    );
    const change = (key: number, values: Partial<DegreeRow>) =>
        setRows(
            rows.map((row) => (row.key === key ? { ...row, ...values } : row)),
        );
    const isEmpty = (row: DegreeRow) =>
        row.degree.trim() + row.institute.trim() + row.year.trim() === '';
    const savedDegrees = page.qualifications.map((row) =>
        degreeKey(row.degree, row.institute ?? '', String(row.year ?? '')),
    );
    const isNewDegree = rows.some(
        (row) =>
            !isEmpty(row) &&
            !savedDegrees.includes(
                degreeKey(row.degree, row.institute, row.year),
            ),
    );

    return (
        <OwnCard
            title={t('doctors.step.degrees')}
            description={t('doctors.step.degrees_text')}
            focusKey={focusKey}
        >
            <ErrorSummary errors={errors} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-5"
                onSubmit={(event) => {
                    event.preventDefault();
                    // An empty row is no degree: it leaves the page too, so row 2 of an error is row 2 here.
                    const kept = rows.filter((row) => !isEmpty(row));
                    setRows(kept);
                    send(
                        'put',
                        page.actions.saveQualifications,
                        {
                            qualifications: kept.map((row) => ({
                                degree: row.degree.trim(),
                                institute: row.institute.trim() || null,
                                year:
                                    applyDigits(row.year.trim(), 'latin') ||
                                    null,
                            })),
                        },
                        { onSaved },
                    );
                }}
            >
                <div
                    id="qualifications"
                    tabIndex={-1}
                    className="flex flex-col gap-5 outline-none"
                >
                    {rows.map((row, index) => (
                        <fieldset
                            key={row.key}
                            className="flex flex-col gap-3 rounded-md border border-border-default p-4"
                        >
                            <legend className="px-1 text-label text-text-secondary">
                                {t('doctors.degree.n', { n: index + 1 })}
                            </legend>
                            <FormField
                                id={`qualifications.${index}.degree`}
                                label={t('doctors.degree.degree')}
                                error={errors[`qualifications.${index}.degree`]}
                                required
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        maxLength={120}
                                        placeholder="MBBS"
                                        value={row.degree}
                                        onChange={(event) =>
                                            change(row.key, {
                                                degree: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                id={`qualifications.${index}.institute`}
                                label={t('doctors.degree.institute')}
                                error={
                                    errors[`qualifications.${index}.institute`]
                                }
                                optional
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        maxLength={160}
                                        value={row.institute}
                                        onChange={(event) =>
                                            change(row.key, {
                                                institute: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                id={`qualifications.${index}.year`}
                                label={t('doctors.degree.year')}
                                hint={t('doctors.degree.year_hint')}
                                error={errors[`qualifications.${index}.year`]}
                                optional
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        inputMode="numeric"
                                        maxLength={4}
                                        className="max-w-32"
                                        value={row.year}
                                        onChange={(event) =>
                                            change(row.key, {
                                                year: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <Button
                                size="sm"
                                variant="ghost"
                                icon={Trash2}
                                className="self-start"
                                aria-label={t('doctors.degree.remove_n', {
                                    n: index + 1,
                                })}
                                onClick={() => {
                                    setErrors({});
                                    setRows(
                                        rows.filter(
                                            (one) => one.key !== row.key,
                                        ),
                                    );
                                }}
                            >
                                {t('doctors.degree.remove')}
                            </Button>
                        </fieldset>
                    ))}
                </div>
                {rows.length < max ? (
                    <Button
                        variant="secondary"
                        icon={Plus}
                        className="self-start"
                        onClick={() =>
                            setRows([
                                ...rows,
                                {
                                    key:
                                        Math.max(
                                            -1,
                                            ...rows.map((row) => row.key),
                                        ) + 1,
                                    degree: '',
                                    institute: '',
                                    year: '',
                                },
                            ])
                        }
                    >
                        {t('doctors.degree.add')}
                    </Button>
                ) : (
                    <p className="text-caption-regular text-text-secondary">
                        {t('doctors.degree.max', { count: max })}
                    </p>
                )}
                <CheckedAgain
                    page={page}
                    ids={isNewDegree ? page.checkedAgain.degrees : []}
                />
                <Actions>
                    <Button type="submit" loading={busy}>
                        {t('doctors.step.save_next')}
                    </Button>
                    {back}
                </Actions>
            </form>
        </OwnCard>
    );
}

function SpecialitiesStep({ page, onSaved, back, focusKey }: StepProps) {
    const { t } = useI18n();
    const nameOf = useName();
    const { busy, submits, errors, send } = useOwnForm();
    const max = page.limits.maxSpecialities;
    // One that is no longer offered is not in the list; it goes with the next save.
    const offered = page.choices.specialities;
    const saved = page.specialities.filter((one) =>
        offered.some((choice) => choice.id === one.id),
    );
    const [ids, setIds] = useState(saved.map((one) => one.id));
    const [primary, setPrimary] = useState(
        saved.find((one) => one.isPrimary)?.id,
    );
    const chosen = offered.filter((one) => ids.includes(one.id));
    const isMain = (id: string) =>
        page.specialities.some((one) => one.id === id && one.isPrimary);
    const isNewClaim = ids.some(
        (id) =>
            !page.checkedAgain.generalPractice.includes(id) &&
            (!page.specialities.some((one) => one.id === id) ||
                (id === primary && !isMain(id))),
    );

    return (
        <OwnCard
            title={t('doctors.step.specialities')}
            description={t('doctors.step.specialities_text', { count: max })}
            focusKey={focusKey}
        >
            <ErrorSummary errors={errors} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-5"
                onSubmit={(event) => {
                    event.preventDefault();
                    send(
                        'put',
                        page.actions.saveSpecialities,
                        { specialities: ids, primary: primary ?? null },
                        { onSaved },
                    );
                }}
            >
                <fieldset
                    id="specialities"
                    tabIndex={-1}
                    aria-describedby={
                        errors.specialities ? 'specialities-error' : undefined
                    }
                    className="flex flex-col gap-1.5 outline-none"
                >
                    <legend className="text-label text-text-primary">
                        {t('doctors.speciality.choose')}
                    </legend>
                    <div className="grid gap-x-6 sm:grid-cols-2">
                        {offered.map((one) => (
                            <Checkbox
                                key={one.id}
                                label={nameOf(one.name)}
                                checked={ids.includes(one.id)}
                                disabled={
                                    ids.length >= max && !ids.includes(one.id)
                                }
                                onCheckedChange={(checked) => {
                                    const next =
                                        checked === true
                                            ? [...ids, one.id]
                                            : ids.filter((id) => id !== one.id);
                                    setIds(next);
                                    setPrimary(
                                        next.length === 1
                                            ? next[0]
                                            : next.find((id) => id === primary),
                                    );
                                }}
                            />
                        ))}
                    </div>
                    <FieldError id="specialities-error">
                        {errors.specialities}
                    </FieldError>
                </fieldset>
                {chosen.length > 1 ? (
                    <div id="primary">
                        <RadioGroup
                            label={t('doctors.speciality.primary')}
                            hint={t('doctors.speciality.primary_hint')}
                            required
                            error={errors.primary}
                            value={primary ?? ''}
                            onChange={setPrimary}
                            options={chosen.map((one) => ({
                                value: one.id,
                                label: nameOf(one.name),
                            }))}
                        />
                    </div>
                ) : null}
                <CheckedAgain
                    page={page}
                    ids={isNewClaim ? page.checkedAgain.specialities : []}
                />
                <Actions>
                    <Button type="submit" loading={busy}>
                        {t('doctors.step.save_next')}
                    </Button>
                    {back}
                </Actions>
            </form>
        </OwnCard>
    );
}

function DocumentsStep({ page, onSaved, back, focusKey }: StepProps) {
    const { t } = useI18n();
    const nameOf = useName();
    const { credentials, missingDocuments, limits, actions } = page;
    const held = credentials.filter((one) =>
        ['pending', 'verified'].includes(one.status),
    ).length;

    return (
        <OwnCard
            title={t('doctors.step.documents')}
            description={t('doctors.step.documents_text')}
            focusKey={focusKey}
        >
            {missingDocuments.length > 0 ? (
                <Alert tone="info" title={t('doctors.document.missing_title')}>
                    <ul className="list-disc pl-5">
                        {missingDocuments.map((one) => (
                            <li key={one.typeCode}>{nameOf(one.typeName)}</li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
            <OwnCredentials credentials={credentials}>
                {(credential) =>
                    takesNextPicture(credential, limits.upload.maxPictures) ? (
                        <NextPicture
                            // A photo that was added empties the card for the next one.
                            key={credential.files.length}
                            url={actions.uploadCredential}
                            credentialId={credential.id}
                            typeCode={credential.typeCode}
                            limits={limits.upload}
                        />
                    ) : null
                }
            </OwnCredentials>
            {held < limits.maxCredentials ? (
                <section
                    aria-label={t('doctors.document.add_title')}
                    className="flex flex-col gap-4 border-t border-border-default pt-5"
                >
                    <h3 className="text-body-strong text-text-primary">
                        {t('doctors.document.add_title')}
                    </h3>
                    <DocumentUpload
                        url={actions.uploadCredential}
                        types={page.documentTypes}
                        limits={limits.upload}
                    />
                </section>
            ) : (
                <p className="text-body text-text-secondary">
                    {t('doctors.document.max', {
                        count: limits.maxCredentials,
                    })}
                </p>
            )}
            <Actions>
                <Button onClick={onSaved}>{t('doctors.step.next')}</Button>
                {back}
            </Actions>
        </OwnCard>
    );
}

function SendStep({
    page,
    back,
    focusKey,
    goTo,
    onAsked,
}: Omit<StepProps, 'onSaved'> & {
    goTo: (step: number) => void;
    /** true = sent, false = the server has answered. */
    onAsked: (isWaiting: boolean) => void;
}) {
    const { t } = useI18n();
    const nameOf = useName();
    const { busy, submits, errors, send } = useOwnForm();
    const unanswered = useRef<{ words: string; key: string } | null>(null);
    const [ticked, setTicked] = useState<number | null>(null);
    const { consent, actions } = page;
    const isTicked = ticked === consent.version;
    const hasPrimary = page.specialities.some((one) => one.isPrimary);
    const open: { key: string; words: string; step: number }[] = [
        ...(hasPrimary
            ? []
            : [
                  {
                      key: 'specialities',
                      words: t('doctors.problem.speciality_missing'),
                      step: 3,
                  },
              ]),
        ...page.missingDocuments.map((one) => ({
            key: one.typeCode,
            words: t('doctors.problem.document_missing', {
                name: nameOf(one.typeName),
            }),
            step: 4,
        })),
    ];
    // The parts that are missing stand in the list above with a button; here the rest of a refusal.
    const others = Object.fromEntries(
        Object.entries(errors).filter(
            ([field]) =>
                field !== 'specialities' && !field.startsWith('documents.'),
        ),
    );

    return (
        <OwnCard
            title={t('doctors.step.send')}
            description={t('doctors.step.send_text')}
            focusKey={focusKey}
        >
            {open.length > 0 ? (
                <Alert
                    tone="warning"
                    title={t('doctors.problem.application_incomplete')}
                    announce={submits > 0}
                    key={submits}
                >
                    <ul className="flex flex-col gap-2">
                        {open.map((part) => (
                            <li
                                key={part.key}
                                className="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span>{part.words}</span>
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    onClick={() => goTo(part.step)}
                                >
                                    {t('doctors.step.go_to', {
                                        name: t(
                                            `doctors.step.${STEPS[part.step - 1]}`,
                                        ),
                                    })}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </Alert>
            ) : (
                <Alert tone="success" title={t('doctors.send.ready')} />
            )}
            {actions.feeOffers ? (
                <Alert tone="info" title={t('doctors.send.fee_title')}>
                    <Link
                        href={actions.feeOffers}
                        className="text-text-link underline"
                    >
                        {t('doctors.send.fee_link')}
                    </Link>
                </Alert>
            ) : null}
            <ErrorSummary errors={others} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-5"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (busy) {
                        return;
                    }

                    // The same key again only while no answer has come to the same words: then the server
                    // does it once at the most. After an answer the next press is a new request.
                    const body = {
                        consent: isTicked,
                        consent_version: consent.version,
                    };
                    const words = JSON.stringify(body);

                    if (unanswered.current?.words !== words) {
                        unanswered.current = { words, key: newKey() };
                    }

                    onAsked(true);
                    send('post', actions.submit, body, {
                        headers: { 'Idempotency-Key': unanswered.current.key },
                        onAnswer: () => {
                            unanswered.current = null;
                            onAsked(false);
                        },
                    });
                }}
            >
                <ConsentText consent={consent} />
                <ConsentTick
                    key={consent.version}
                    checked={isTicked}
                    onChange={(checked) =>
                        setTicked(checked ? consent.version : null)
                    }
                    error={errors.consent}
                />
                <Actions>
                    <Button
                        type="submit"
                        loading={busy}
                        disabled={consent.version === 0}
                    >
                        {t('doctors.send.button')}
                    </Button>
                    {back}
                </Actions>
            </form>
        </OwnCard>
    );
}

/** A random UUID; `crypto.randomUUID` is missing on a page opened without https (a phone on the office network). */
function newKey(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes]
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');

    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}

export default function ApplicationForm(page: ApplicationFormPageProps) {
    const { t, digits, grouping } = useI18n();
    const [step, setStep] = useState(1);
    const [isAsked, setAsked] = useState(false);
    const [moves, setMoves] = useState(0);
    const goTo = (next: number) => {
        setStep(next);
        setMoves((count) => count + 1);
    };
    const shared = (number: number) => ({
        page,
        focusKey: step === number ? moves : 0,
        onSaved: () => goTo(number + 1),
        back: (
            <Button variant="secondary" onClick={() => goTo(number - 1)}>
                {t('doctors.step.back')}
            </Button>
        ),
    });

    return (
        <AuthWorkArea
            surface="console"
            title={t('doctors.application.title')}
            activeKey="application"
        >
            <Head title={t('doctors.application.title')} />
            <div className="flex flex-col gap-5">
                {page.reviewerMessage ? (
                    <Alert
                        tone="warning"
                        title={t(
                            page.status === 'rejected'
                                ? 'doctors.application.rejected_title'
                                : 'doctors.application.changes_title',
                        )}
                        className="max-w-2xl"
                    >
                        <p className="whitespace-pre-line">
                            {page.reviewerMessage}
                        </p>
                    </Alert>
                ) : null}
                <div className="max-w-2xl">
                    <Stepper
                        label={t('doctors.application.title')}
                        steps={STEPS.map((name) => t(`doctors.step.${name}`))}
                        current={step}
                    />
                </div>
                <div hidden={step !== 1}>
                    <AboutStep {...shared(1)} />
                </div>
                <div hidden={step !== 2}>
                    <DegreesStep {...shared(2)} />
                </div>
                <div hidden={step !== 3}>
                    <SpecialitiesStep {...shared(3)} />
                </div>
                <div hidden={step !== 4}>
                    <DocumentsStep {...shared(4)} />
                </div>
                {step === 5 && isAsked ? <FailedNote what="repeat" /> : null}
                <div hidden={step !== 5}>
                    <SendStep {...shared(5)} goTo={goTo} onAsked={setAsked} />
                </div>
                {page.eraseOn ? (
                    <p className="max-w-2xl text-caption-regular text-text-secondary">
                        {t('doctors.application.erase_on', {
                            date: formatDate(page.eraseOn, {
                                digits,
                                grouping,
                            }),
                        })}
                    </p>
                ) : null}
                {page.actions.withdraw ? (
                    <WithdrawApplication url={page.actions.withdraw} />
                ) : null}
            </div>
        </AuthWorkArea>
    );
}
