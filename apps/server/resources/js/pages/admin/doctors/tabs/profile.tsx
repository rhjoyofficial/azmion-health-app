// AD-12, tab "profile" (plan-WP-11). Owner: group B. Identity, degrees, specialities, and the change that waits.
// Each form takes its values AND the version they were read with at the moment it opens (decisions 12 and 47): a page that
// comes back from another save must not put a new version under old values.
import type { RequestPayload } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { DoctorIdentity } from '@/kit/doctors/doctor-identity';
import { RestOfErrors } from '@/kit/doctors/form-parts';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DoctorProfileTab,
    DoctorSex,
    DoctorShowPageProps,
} from '@/types/doctors-pages';
import type { DoctorTabProps } from './registry';

const LONGEST_REASON = 500;
const MOST_DEGREES = 12;

type FormProps = {
    data: DoctorProfileTab;
    page: DoctorShowPageProps;
    onClose: () => void;
};

/** A button that breaks its words into lines before it runs past a narrow page. */
const LONG_WORDS = 'h-auto min-h-touch max-w-full py-2 whitespace-normal';

export default function ProfileTab({ data, page }: DoctorTabProps<'profile'>) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [open, setOpen] = useState<
        'identity' | 'specialities' | 'bmdc' | null
    >(null);
    const close = () => setOpen(null);
    // The server sends no address on the reader's own record and for a doctor who left; the correction stands for all three.
    const canWrite = data.actions.correctBmdc !== null;

    return (
        <div className="flex flex-col gap-6">
            {data.pendingChange === null ? null : (
                <PendingChange
                    key={page.version}
                    change={data.pendingChange}
                    data={data}
                    page={page}
                />
            )}
            <AdminCard
                title={t('doctors_admin.identity.title')}
                actions={
                    !canWrite ? null : (
                        <>
                            <Button
                                variant="secondary"
                                className={LONG_WORDS}
                                onClick={() => setOpen('identity')}
                            >
                                {t('doctors_admin.profile.edit')}
                            </Button>
                            <Button
                                variant="secondary"
                                className={LONG_WORDS}
                                onClick={() => setOpen('specialities')}
                            >
                                {t('doctors_admin.profile.specialities.edit')}
                            </Button>
                            <Button
                                variant="secondary"
                                className={LONG_WORDS}
                                onClick={() => setOpen('bmdc')}
                            >
                                {t('doctors_admin.profile.bmdc.edit')}
                            </Button>
                        </>
                    )
                }
            >
                {!canWrite && page.doctor.status !== 'left' ? (
                    <p className="text-body text-text-secondary">
                        {t('doctors_admin.own.body')}
                    </p>
                ) : null}
                <DoctorIdentity photoName={page.doctor.name} doctor={data} />
            </AdminCard>
            {open === 'identity' ? (
                <IdentityForm data={data} page={page} onClose={close} />
            ) : null}
            {open === 'specialities' ? (
                <SpecialitiesForm data={data} page={page} onClose={close} />
            ) : null}
            {open === 'bmdc' ? (
                <BmdcForm data={data} page={page} onClose={close} run={run} />
            ) : null}
            {dialog}
        </div>
    );
}

/** What patients would see, next to what they see now (decision 47). */
function PendingChange({
    change: shown,
    data,
    page,
}: {
    change: NonNullable<DoctorProfileTab['pendingChange']>;
    data: DoctorProfileTab;
    page: DoctorShowPageProps;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [version] = useState(page.version);
    const [change] = useState(shown);
    const [asking, setAsking] = useState<'accept' | 'decline' | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const rows = [
        [t('doctors_admin.identity.bio_bn'), 'bn', data.bioBn, change.bioBn],
        [t('doctors_admin.identity.bio_en'), 'en', data.bioEn, change.bioEn],
    ] as const;
    const none = t('doctors_admin.identity.none');

    return (
        <AdminCard
            title={t('doctors_admin.profile.pending.title')}
            description={t('doctors_admin.profile.pending.sent', {
                date: format.dateTime(change.submittedAt),
            })}
        >
            <RestOfErrors errors={errors} />
            {change.photoUrl === null ? null : (
                <Compare
                    label={t('doctors_admin.change.photo')}
                    now={
                        data.photoUrl === null ? (
                            t('doctors_admin.identity.photo.none')
                        ) : (
                            <Photo
                                url={data.photoUrl}
                                name={`${page.doctor.name}, ${t('doctors_admin.profile.pending.now')}`}
                            />
                        )
                    }
                    next={
                        <Photo
                            url={change.photoUrl}
                            name={`${page.doctor.name}, ${t('doctors_admin.profile.pending.new')}`}
                        />
                    }
                />
            )}
            {rows.map(([label, language, now, next]) =>
                next === null ? null : (
                    <Compare
                        key={language}
                        label={label}
                        now={<span lang={language}>{now || none}</span>}
                        next={<span lang={language}>{next || none}</span>}
                    />
                ),
            )}
            {change.decideUrl === null ? (
                <p className="text-body text-text-secondary">
                    {t('doctors_admin.own.body')}
                </p>
            ) : (
                <div className="flex flex-wrap gap-3">
                    <Button onClick={() => setAsking('accept')}>
                        {t('doctors_admin.profile.pending.accept')}
                    </Button>
                    <Button
                        variant="secondary"
                        onClick={() => setAsking('decline')}
                    >
                        {t('doctors_admin.profile.pending.decline')}
                    </Button>
                </div>
            )}
            {asking === null ? null : (
                <ConfirmDialog
                    open
                    onOpenChange={(next) =>
                        next ? undefined : setAsking(null)
                    }
                    title={t(`doctors_admin.profile.pending.${asking}.title`)}
                    description={
                        asking === 'decline'
                            ? t('doctors_admin.judge.reads')
                            : undefined
                    }
                    confirmLabel={t(`doctors_admin.profile.pending.${asking}`)}
                    tone={asking === 'decline' ? 'danger' : 'confirm'}
                    reasonRequired={
                        asking === 'decline'
                            ? { minLength: 1, maxLength: LONGEST_REASON }
                            : undefined
                    }
                    busy={isBusy}
                    onConfirm={(reason) => {
                        setIsBusy(true);
                        setErrors({});
                        router.visit(change.decideUrl ?? '', {
                            method: 'post',
                            data: {
                                decision: asking,
                                ...(reason === undefined ? {} : { reason }),
                                version,
                            },
                            preserveScroll: true,
                            preserveState: keepUnlessStale,
                            // Not when it finishes: without an answer the typed reason stays.
                            onSuccess: () => setAsking(null),
                            onError: (errors) => {
                                setErrors(errors);
                                setAsking(null);
                            },
                            onFinish: () => setIsBusy(false),
                        });
                    }}
                />
            )}
        </AdminCard>
    );
}

function Photo({ url, name }: { url: string; name: string }) {
    const { t } = useI18n();

    return (
        <img
            src={url}
            alt={t('doctors_admin.identity.photo', { name })}
            className="size-32 rounded-lg bg-surface-sunken object-cover"
            referrerPolicy="no-referrer"
        />
    );
}

function Compare({
    label,
    now,
    next,
}: {
    label: string;
    now: ReactNode;
    next: ReactNode;
}) {
    const { t } = useI18n();

    return (
        <section aria-label={label} className="flex flex-col gap-2">
            <h3 className="text-body-strong text-text-primary">{label}</h3>
            <dl className="grid gap-4 sm:grid-cols-2">
                {(
                    [
                        ['now', now],
                        ['new', next],
                    ] as const
                ).map(([key, value]) => (
                    <div
                        key={key}
                        className="flex min-w-0 flex-col gap-1 rounded-md bg-surface-sunken p-4"
                    >
                        <dt className="text-small text-text-secondary">
                            {t(`doctors_admin.profile.pending.${key}`)}
                        </dt>
                        <dd className="text-body break-words whitespace-pre-line text-text-primary">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

/** One save of this tab without a fresh second step: the values, the reason and the version of the moment it opened. */
function useSave(onClose: () => void) {
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    return {
        isBusy,
        errors,
        setErrors,
        save: (method: 'patch' | 'put', url: string, data: RequestPayload) => {
            setIsBusy(true);
            router.visit(url, {
                method,
                data,
                preserveScroll: true,
                preserveState: keepUnlessStale,
                onSuccess: onClose,
                onError: setErrors,
                onFinish: () => setIsBusy(false),
            });
        },
    };
}

type Degree = { degree: string; institute: string; year: string };

function IdentityForm({ data, page, onClose }: FormProps) {
    const { t } = useI18n();
    const format = useFormat();
    // Everything the form was opened with, the version among it.
    const [opened] = useState({
        version: page.version,
        url: data.actions.saveIdentity ?? '',
        sexes: data.choices.sexes,
    });
    const [name, setName] = useState(page.doctor.name);
    const [title, setTitle] = useState(page.doctor.title ?? '');
    const [sex, setSex] = useState<DoctorSex>(data.sex);
    const [degrees, setDegrees] = useState<Degree[]>(() =>
        data.qualifications.map((item) => ({
            degree: item.degree,
            institute: item.institute ?? '',
            year: item.year === null ? '' : String(item.year),
        })),
    );
    const [reason, setReason] = useState('');
    const { isBusy, errors, setErrors, save } = useSave(onClose);
    const change = (index: number, part: Partial<Degree>) =>
        setDegrees((all) =>
            all.map((row, at) => (at === index ? { ...row, ...part } : row)),
        );

    const send = () => {
        const found: Record<string, string> = {};
        const missing = t('forms.required');

        if (name.trim() === '') {
            found.name = missing;
        }
        if (reason.trim() === '') {
            found.reason = missing;
        }
        degrees.forEach((row, index) => {
            const year = applyDigits(row.year.trim(), 'latin');

            if (row.degree.trim() === '') {
                found[`qualifications.${index}.degree`] = missing;
            }
            if (year !== '' && !/^\d{4}$/.test(year)) {
                found[`qualifications.${index}.year`] = t(
                    'doctors_admin.profile.year.wrong',
                );
            }
        });
        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        save('patch', opened.url, {
            name: name.trim(),
            title: title.trim(),
            sex,
            qualifications: degrees.map((row) => ({
                degree: row.degree.trim(),
                institute: row.institute.trim(),
                year:
                    row.year.trim() === ''
                        ? null
                        : Number(applyDigits(row.year.trim(), 'latin')),
            })),
            reason: reason.trim(),
            version: opened.version,
        });
    };
    const shown = [
        'name',
        'title',
        'sex',
        'reason',
        ...degrees.flatMap((_row, index) =>
            ['degree', 'institute', 'year'].map(
                (field) => `qualifications.${index}.${field}`,
            ),
        ),
    ];

    return (
        <Sheet
            open
            onOpenChange={(next) => (next ? undefined : onClose())}
            title={t('doctors_admin.profile.edit.title')}
            description={t('doctors_admin.profile.edit.hint')}
            footer={<SaveButton isBusy={isBusy} onClick={send} />}
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                <RestOfErrors errors={errors} shown={shown} />
                <FormField
                    label={t('doctors_admin.identity.name')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={120}
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('doctors_admin.identity.title_field')}
                    error={errors.title}
                    optional
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={80}
                            value={title}
                            onChange={(event) => setTitle(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('doctors_admin.identity.sex')}
                    error={errors.sex}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={sex}
                            onChange={(event) =>
                                setSex(event.target.value as DoctorSex)
                            }
                            options={opened.sexes.map((value) => ({
                                value,
                                label: t(`doctors_admin.identity.sex.${value}`),
                            }))}
                        />
                    )}
                </FormField>
                {degrees.map((row, index) => {
                    const number = format.number(index + 1);

                    return (
                        <fieldset
                            key={index}
                            className="flex flex-col gap-4 rounded-md border border-border-default p-4"
                        >
                            <legend className="px-1 text-label text-text-primary">
                                {t('doctors_admin.profile.degree.row', {
                                    number,
                                })}
                            </legend>
                            <FormField
                                label={t('doctors_admin.profile.degree')}
                                error={errors[`qualifications.${index}.degree`]}
                                required
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        maxLength={120}
                                        value={row.degree}
                                        onChange={(event) =>
                                            change(index, {
                                                degree: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('doctors_admin.profile.institute')}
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
                                            change(index, {
                                                institute: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                            <div className="flex items-end gap-3">
                                <FormField
                                    className="flex-1"
                                    label={t('doctors_admin.profile.year')}
                                    error={
                                        errors[`qualifications.${index}.year`]
                                    }
                                    optional
                                >
                                    {(control) => (
                                        <TextInput
                                            {...control}
                                            inputMode="numeric"
                                            maxLength={4}
                                            value={row.year}
                                            onChange={(event) =>
                                                change(index, {
                                                    year: event.target.value,
                                                })
                                            }
                                        />
                                    )}
                                </FormField>
                                <IconButton
                                    icon={Trash2}
                                    label={t(
                                        'doctors_admin.profile.degree.remove',
                                        { number },
                                    )}
                                    onClick={() => {
                                        // The messages stand by place in the list, so they go when a place goes.
                                        setErrors({});
                                        setDegrees((all) =>
                                            all.filter(
                                                (_row, at) => at !== index,
                                            ),
                                        );
                                    }}
                                />
                            </div>
                        </fieldset>
                    );
                })}
                {degrees.length < MOST_DEGREES ? (
                    <Button
                        variant="secondary"
                        icon={Plus}
                        className="self-start"
                        onClick={() =>
                            setDegrees((all) => [
                                ...all,
                                { degree: '', institute: '', year: '' },
                            ])
                        }
                    >
                        {t('doctors_admin.profile.degree.add')}
                    </Button>
                ) : null}
                <ReasonField
                    value={reason}
                    onChange={setReason}
                    error={errors.reason}
                />
            </div>
        </Sheet>
    );
}

function SpecialitiesForm({ data, page, onClose }: FormProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const [opened] = useState(() => {
        // One the doctor has and nobody new can choose stays in the list, so that a save does not lose it unseen.
        const extra = data.specialities.filter((own) =>
            data.choices.specialities.every((choice) => choice.id !== own.id),
        );

        return {
            version: page.version,
            url: data.actions.saveSpecialities ?? '',
            choices: [...data.choices.specialities, ...extra],
            max: data.choices.maxSpecialities,
        };
    });
    const [chosen, setChosen] = useState<string[]>(() =>
        data.specialities.map((item) => item.id),
    );
    const [primary, setPrimary] = useState(
        () => data.specialities.find((item) => item.isPrimary)?.id ?? '',
    );
    const [reason, setReason] = useState('');
    const { isBusy, errors, setErrors, save } = useSave(onClose);

    const send = () => {
        const found: Record<string, string> = {};

        if (primary === '') {
            found.primary = t(
                'doctors_admin.profile.specialities.primary.none',
            );
        }
        if (reason.trim() === '') {
            found.reason = t('forms.required');
        }
        setErrors(found);

        if (Object.keys(found).length === 0) {
            save('put', opened.url, {
                specialities: chosen,
                primary,
                reason: reason.trim(),
                version: opened.version,
            });
        }
    };

    return (
        <Sheet
            open
            onOpenChange={(next) => (next ? undefined : onClose())}
            title={t('doctors_admin.profile.specialities.title')}
            description={t('doctors_admin.profile.specialities.hint', {
                max: format.number(opened.max),
            })}
            footer={<SaveButton isBusy={isBusy} onClick={send} />}
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                <RestOfErrors errors={errors} shown={['primary', 'reason']} />
                <fieldset className="flex flex-col gap-3">
                    <legend className="mb-2 text-label text-text-primary">
                        {t('doctors_admin.profile.specialities.title')}
                    </legend>
                    {opened.choices.map((choice) => {
                        const isChosen = chosen.includes(choice.id);

                        return (
                            <Checkbox
                                key={choice.id}
                                label={choice.name[locale]}
                                checked={isChosen}
                                disabled={
                                    !isChosen && chosen.length >= opened.max
                                }
                                onCheckedChange={(checked) => {
                                    setChosen((all) =>
                                        checked === true
                                            ? [...all, choice.id]
                                            : all.filter(
                                                  (id) => id !== choice.id,
                                              ),
                                    );

                                    if (
                                        checked !== true &&
                                        primary === choice.id
                                    ) {
                                        setPrimary('');
                                    }
                                }}
                            />
                        );
                    })}
                </fieldset>
                <FormField
                    label={t('doctors_admin.profile.specialities.primary')}
                    error={errors.primary}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={t(
                                'doctors_admin.profile.specialities.primary.none',
                            )}
                            value={primary}
                            onChange={(event) => setPrimary(event.target.value)}
                            options={opened.choices
                                .filter((choice) => chosen.includes(choice.id))
                                .map((choice) => ({
                                    value: choice.id,
                                    label: choice.name[locale],
                                }))}
                        />
                    )}
                </FormField>
                <ReasonField
                    value={reason}
                    onChange={setReason}
                    error={errors.reason}
                />
            </div>
        </Sheet>
    );
}

/** The number itself: a fresh second step, and the words of the register (decision 47). */
function BmdcForm({
    data,
    page,
    onClose,
    run,
}: FormProps & { run: RunAction }) {
    const { t } = useI18n();
    const [number, setNumber] = useState(page.doctor.bmdcNumber);
    const [version] = useState(page.version);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    return (
        <ConfirmDialog
            open
            onOpenChange={(next) => (next ? undefined : onClose())}
            title={t('doctors_admin.profile.bmdc.title')}
            description={t('doctors_admin.profile.bmdc.body')}
            confirmLabel={t('doctors_admin.profile.save')}
            reasonRequired={{ minLength: 1, maxLength: LONGEST_REASON }}
            busy={isBusy}
            onConfirm={(reason) => {
                setIsBusy(true);
                setErrors({});
                run(
                    {
                        method: 'post',
                        url: data.actions.correctBmdc?.url ?? '',
                        data: { bmdc_number: number.trim(), reason, version },
                    },
                    {
                        onSuccess: onClose,
                        onDeferred: onClose,
                        onError: setErrors,
                        onFinish: () => setIsBusy(false),
                    },
                );
            }}
        >
            <RestOfErrors errors={errors} shown={['bmdc_number']} />
            <FormField
                label={t('doctors_admin.profile.bmdc.field')}
                error={errors.bmdc_number}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        className="text-mono"
                        autoComplete="off"
                        maxLength={40}
                        value={number}
                        onChange={(event) => setNumber(event.target.value)}
                    />
                )}
            </FormField>
        </ConfirmDialog>
    );
}

function ReasonField({
    value,
    onChange,
    error,
}: {
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <FormField
            label={t('doctors_admin.profile.reason')}
            error={error}
            required
        >
            {(control) => (
                <Textarea
                    {...control}
                    rows={3}
                    maxLength={LONGEST_REASON}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            )}
        </FormField>
    );
}

function SaveButton({
    isBusy,
    onClick,
}: {
    isBusy: boolean;
    onClick: () => void;
}) {
    const { t } = useI18n();

    return (
        <Button className="w-full" loading={isBusy} onClick={onClick}>
            {t('doctors_admin.profile.save')}
        </Button>
    );
}
