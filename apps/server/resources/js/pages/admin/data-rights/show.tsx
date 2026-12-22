// AD-23 one data rights request (plan-WP-08 decisions 32, 33, 35). The one WP-08 admin page that
// may show health words: what the patient wrote and, for a correction, the blood group; the server
// logs every open. Work on it: assign to me, move it to a next status with a note and an outcome,
// fix profile fields of a correction (sent with the row version, so a stale save comes back as the
// fresh page), make a failed export file again. The correction form and the version it sends are
// ONE snapshot of the profile: a visit that keeps the page (assign to me, a retry) and brings a
// newer profile never puts the new version beside old values. An untouched form goes on from the
// fresh values; a form with typing keeps its own version, says so, and the server refuses it. Running a deletion says in plain words what happens
// and to whom, asks for the last 3 digits of the masked phone, and goes through the step-up; a
// refusal comes back under `runDeletion`: the message first, then one line per blocking data type.
import { Link, router, usePage } from '@inertiajs/react';
import { History, RotateCcw, Trash2, UserCheck } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { RequestStatus } from '@/kit/accounts/request-status';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { DataRequestPageProps } from '@/types/admin-pages';

const TEXT_MAX = 1000;
const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
const SEXES = ['female', 'male', 'other', 'unknown'] as const;

type NextStatus = DataRequestPageProps['nextStatuses'][number];

type Correction = NonNullable<DataRequestPageProps['correction']>;

type CorrectionForm = {
    name: string;
    birthDate: string | null;
    sex: Correction['sex'];
    preferredLanguage: Correction['preferredLanguage'];
    bloodGroup: string;
};

function formOf(correction: Correction | null): CorrectionForm {
    return {
        name: correction?.name ?? '',
        birthDate: correction?.birthDate ?? null,
        sex: correction?.sex ?? 'unknown',
        preferredLanguage: correction?.preferredLanguage ?? 'bn',
        bloodGroup: correction?.bloodGroup ?? '',
    };
}

function sameValues(a: CorrectionForm, b: CorrectionForm): boolean {
    return (
        a.name.trim() === b.name.trim() &&
        a.birthDate === b.birthDate &&
        a.sex === b.sex &&
        a.preferredLanguage === b.preferredLanguage &&
        a.bloodGroup === b.bloodGroup
    );
}

/** The lines of a server refusal: one string per line, or a list of strings. */
function linesOf(raw: unknown): string[] {
    if (raw === undefined || raw === null || raw === '') {
        return [];
    }

    return (Array.isArray(raw) ? raw.map(String) : String(raw).split('\n'))
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

function strings(errors: Record<string, unknown>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).map(([key, value]) => [key, String(value)]),
    );
}

export default function DataRequest({
    request,
    correction,
    nextStatuses,
    actions,
}: DataRequestPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage();
    const { run, dialog } = useAdminRun();
    const shared = (props.errors ?? {}) as Record<string, unknown>;
    const [next, setNext] = useState<NextStatus | ''>('');
    const [note, setNote] = useState('');
    const [outcome, setOutcome] = useState('');
    // The profile the form was filled from: its values and its version go together.
    const [base, setBase] = useState<Correction | null>(correction);
    const [fields, setFields] = useState<CorrectionForm>(() =>
        formOf(correction),
    );
    const [last3, setLast3] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<
        'update' | 'assign' | 'retry' | 'delete' | null
    >(null);
    const refusal = linesOf(shared.runDeletion);
    const stale =
        typeof shared.stale_write === 'string' ? shared.stale_write : null;
    const corrected =
        correction !== null &&
        base !== null &&
        !sameValues(fields, formOf(base));
    // A newer profile came under the form, on a visit that kept the page.
    const moved =
        correction !== null &&
        (base === null || correction.version !== base.version);
    // What was typed would be lost by taking the fresh values, so the form keeps its own snapshot.
    const outdated =
        moved && corrected && !sameValues(fields, formOf(correction));
    const refill = () => {
        setBase(correction);
        setFields(formOf(correction));
    };

    if (moved && !outdated) {
        // Nothing typed is lost: the form goes on from the fresh values and their version.
        refill();
    }

    const phoneEnd = request.requester.phoneMasked.slice(-3);

    const patch = (
        url: string,
        data: Record<string, string | boolean | null>,
        kind: 'update' | 'assign' | 'retry',
        onSuccess?: (page: { props: unknown }) => void,
    ) => {
        setBusy(kind);
        router.visit(url, {
            method: 'patch',
            data,
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onSuccess,
            onError: (failed) => setErrors(strings(failed)),
            onFinish: () => setBusy(null),
        });
    };

    const save = () => {
        const problems: Record<string, string> = {};

        if (next === '') {
            problems.status = t('accounts.admin.request.error.status');
        }

        if ((next === 'done' || next === 'refused') && outcome.trim() === '') {
            problems.outcome = t('accounts.admin.request.error.outcome');
        }

        if (corrected && fields.name.trim() === '') {
            problems.name = t('accounts.admin.request.error.name');
        }

        setErrors(problems);

        if (Object.keys(problems).length > 0 || actions.update === null) {
            return;
        }

        const sendsCorrection = corrected && base !== null;

        patch(
            actions.update,
            {
                status: next,
                note: note.trim(),
                outcome: outcome.trim(),
                ...(sendsCorrection
                    ? {
                          name: fields.name.trim(),
                          birth_date: fields.birthDate,
                          sex: fields.sex,
                          preferred_language: fields.preferredLanguage,
                          blood_group:
                              fields.bloodGroup === ''
                                  ? null
                                  : fields.bloodGroup,
                          // The version these values were typed on, never a newer one.
                          version: base.version,
                      }
                    : {}),
            },
            'update',
            (page) => {
                setNext('');
                setNote('');
                setOutcome('');

                if (sendsCorrection) {
                    // The server took the correction: go on from what it saved.
                    const saved =
                        (page.props as Partial<DataRequestPageProps>)
                            .correction ?? null;

                    setBase(saved);
                    setFields(formOf(saved));
                }
            },
        );
    };

    const runDeletion = () => {
        if (actions.runDeletion === null) {
            return;
        }

        if (last3 !== phoneEnd) {
            setErrors({
                last3: t('accounts.admin.request.delete.error', {
                    phone: request.requester.phoneMasked,
                }),
            });

            return;
        }

        setErrors({});
        setBusy('delete');
        run(
            { method: 'post', url: actions.runDeletion, data: { last3 } },
            {
                onSuccess: () => setLast3(''),
                onError: (failed) => setErrors(strings(failed)),
                onFinish: () => setBusy(null),
            },
        );
    };

    const facts: [string, string][] = [
        [
            t('accounts.admin.requests.column.type'),
            t(`accounts.admin.requests.type.${request.type}`),
        ],
        [
            t('accounts.admin.request.fact.origin'),
            t(`accounts.admin.request.origin.${request.origin}`),
        ],
        [
            t('accounts.admin.request.fact.requester'),
            `${request.requester.name} (${request.requester.phoneMasked})`,
        ],
        [t('accounts.admin.request.fact.person'), request.person.name],
        [
            t('accounts.admin.requests.column.asked'),
            format.dateTime(request.createdAt),
        ],
        [t('accounts.admin.requests.column.due'), format.date(request.dueAt)],
        [
            t('accounts.admin.requests.column.assigned'),
            request.assignedToName ?? t('accounts.admin.requests.unassigned'),
        ],
        ...(request.closedAt
            ? ([
                  [
                      t('accounts.admin.request.fact.closed'),
                      format.dateTime(request.closedAt),
                  ],
              ] as [string, string][])
            : []),
    ];

    const setField = <K extends keyof CorrectionForm>(
        field: K,
        value: CorrectionForm[K],
    ) => setFields((current) => ({ ...current, [field]: value }));

    return (
        <AdminPage
            title={t(`accounts.admin.request.title.${request.type}`)}
            description={t('accounts.admin.request.description')}
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                <Link
                    href={actions.history}
                    className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline-offset-4 hover:underline"
                >
                    <Icon icon={History} size="sm" />
                    {t('admin_common.history')}
                </Link>
            }
            dialog={dialog}
        >
            {stale ? <Alert tone="danger" title={stale} announce /> : null}
            {refusal.length > 0 ? (
                <Alert tone="danger" title={refusal[0]} announce>
                    {refusal.length > 1 ? (
                        <ul className="list-disc pl-5">
                            {refusal.slice(1).map((line) => (
                                <li key={line}>{line}</li>
                            ))}
                        </ul>
                    ) : null}
                </Alert>
            ) : null}
            <AdminCard
                title={request.person.name}
                actions={
                    <RequestStatus
                        status={request.status}
                        viewer="staff"
                        overdue={request.overdue}
                        exportFile={request.export}
                    />
                }
            >
                <dl className="grid gap-x-6 gap-y-2 text-body sm:grid-cols-[max-content_1fr]">
                    {facts.map(([label, value]) => (
                        <div key={label} className="contents">
                            <dt className="text-text-secondary">{label}</dt>
                            <dd className="text-text-primary">{value}</dd>
                        </div>
                    ))}
                </dl>
                {request.outcome ? (
                    <div className="flex flex-col gap-1">
                        <h3 className="text-label text-text-secondary">
                            {t('accounts.admin.request.outcome')}
                        </h3>
                        <p className="text-body whitespace-pre-wrap text-text-primary">
                            {request.outcome}
                        </p>
                    </div>
                ) : null}
                <div className="flex flex-wrap items-center gap-3">
                    {actions.assignToMe ? (
                        <Button
                            variant="secondary"
                            icon={UserCheck}
                            loading={busy === 'assign'}
                            onClick={() =>
                                patch(
                                    actions.assignToMe ?? '',
                                    { assign: 'me' },
                                    'assign',
                                )
                            }
                        >
                            {t('accounts.admin.request.assign')}
                        </Button>
                    ) : null}
                    {actions.retryExport ? (
                        <Button
                            variant="secondary"
                            icon={RotateCcw}
                            loading={busy === 'retry'}
                            onClick={() =>
                                patch(
                                    actions.retryExport ?? '',
                                    { retry_export: true },
                                    'retry',
                                )
                            }
                        >
                            {t('accounts.admin.request.retry_export')}
                        </Button>
                    ) : null}
                </div>
            </AdminCard>
            {request.details ? (
                <AdminCard
                    title={t('accounts.admin.request.details.title')}
                    description={t('accounts.admin.request.details.care')}
                >
                    <p className="text-body whitespace-pre-wrap text-text-primary">
                        {request.details}
                    </p>
                </AdminCard>
            ) : null}
            {actions.update ? (
                <AdminCard title={t('accounts.admin.request.work.title')}>
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            save();
                        }}
                    >
                        <FormField
                            label={t('accounts.admin.request.next')}
                            hint={
                                next === ''
                                    ? undefined
                                    : t(
                                          `accounts.admin.request.next_hint.${next}`,
                                      )
                            }
                            error={errors.status}
                            required
                        >
                            {(control) => (
                                <Select
                                    {...control}
                                    value={next}
                                    onChange={(event) =>
                                        setNext(
                                            event.target.value as NextStatus,
                                        )
                                    }
                                    options={nextStatuses.map((status) => ({
                                        value: status,
                                        label: t(
                                            `accounts.admin.request.next.${status}`,
                                        ),
                                    }))}
                                />
                            )}
                        </FormField>
                        {correction ? (
                            <fieldset className="flex flex-col gap-4 rounded-md border border-border-default p-4">
                                <legend className="px-1 text-label text-text-primary">
                                    {t(
                                        'accounts.admin.request.correction.title',
                                    )}
                                </legend>
                                <p className="text-small text-text-secondary">
                                    {t(
                                        'accounts.admin.request.correction.hint',
                                    )}
                                </p>
                                {outdated ? (
                                    <Alert
                                        tone="warning"
                                        title={t(
                                            'accounts.admin.request.correction.changed',
                                        )}
                                        announce
                                    >
                                        <div className="flex flex-col items-start gap-2">
                                            {t(
                                                'accounts.admin.request.correction.changed_body',
                                            )}
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                onClick={refill}
                                            >
                                                {t(
                                                    'accounts.admin.request.correction.reload',
                                                )}
                                            </Button>
                                        </div>
                                    </Alert>
                                ) : null}
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField
                                        label={t(
                                            'accounts.admin.request.correction.name',
                                        )}
                                        error={errors.name}
                                    >
                                        {(control) => (
                                            <TextInput
                                                {...control}
                                                autoComplete="off"
                                                value={fields.name}
                                                onChange={(event) =>
                                                    setField(
                                                        'name',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'accounts.admin.request.correction.birth_date',
                                        )}
                                        error={errors.birth_date}
                                    >
                                        {(control) => (
                                            <DateInput
                                                {...control}
                                                value={fields.birthDate}
                                                onValueChange={(result) =>
                                                    setField(
                                                        'birthDate',
                                                        result.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'accounts.admin.request.correction.sex',
                                        )}
                                        error={errors.sex}
                                    >
                                        {(control) => (
                                            <Select
                                                {...control}
                                                placeholder={false}
                                                value={fields.sex}
                                                onChange={(event) =>
                                                    setField(
                                                        'sex',
                                                        event.target
                                                            .value as Correction['sex'],
                                                    )
                                                }
                                                options={SEXES.map((sex) => ({
                                                    value: sex,
                                                    label: t(
                                                        `accounts.admin.request.sex.${sex}`,
                                                    ),
                                                }))}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'accounts.admin.request.correction.language',
                                        )}
                                        error={errors.preferred_language}
                                    >
                                        {(control) => (
                                            <Select
                                                {...control}
                                                placeholder={false}
                                                value={fields.preferredLanguage}
                                                onChange={(event) =>
                                                    setField(
                                                        'preferredLanguage',
                                                        event.target
                                                            .value as Correction['preferredLanguage'],
                                                    )
                                                }
                                                options={[
                                                    {
                                                        value: 'bn',
                                                        label: t(
                                                            'common.language.bn',
                                                        ),
                                                    },
                                                    {
                                                        value: 'en',
                                                        label: t(
                                                            'common.language.en',
                                                        ),
                                                    },
                                                ]}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'accounts.admin.request.correction.blood_group',
                                        )}
                                        error={errors.blood_group}
                                    >
                                        {(control) => (
                                            <Select
                                                {...control}
                                                placeholder={false}
                                                value={fields.bloodGroup}
                                                onChange={(event) =>
                                                    setField(
                                                        'bloodGroup',
                                                        event.target.value,
                                                    )
                                                }
                                                options={[
                                                    {
                                                        value: '',
                                                        label: t(
                                                            'accounts.admin.request.correction.blood_unknown',
                                                        ),
                                                    },
                                                    ...BLOOD_GROUPS.map(
                                                        (group) => ({
                                                            value: group,
                                                            label: group,
                                                        }),
                                                    ),
                                                ]}
                                            />
                                        )}
                                    </FormField>
                                </div>
                            </fieldset>
                        ) : null}
                        <FormField
                            label={t('accounts.admin.request.note')}
                            hint={t('accounts.admin.request.note_hint')}
                            error={errors.note}
                            optional
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={2}
                                    maxLength={TEXT_MAX}
                                    value={note}
                                    onChange={(event) =>
                                        setNote(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('accounts.admin.request.outcome_field')}
                            hint={t('accounts.admin.request.outcome_hint')}
                            error={errors.outcome}
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={3}
                                    maxLength={TEXT_MAX}
                                    value={outcome}
                                    onChange={(event) =>
                                        setOutcome(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            type="submit"
                            loading={busy === 'update'}
                            className="self-start"
                        >
                            {t('admin_common.save_change')}
                        </Button>
                    </form>
                </AdminCard>
            ) : null}
            {actions.runDeletion ? (
                <AdminCard
                    title={t('accounts.admin.request.delete.title', {
                        name: request.person.name,
                    })}
                    className="border-border-danger"
                >
                    <p className="text-body text-text-primary">
                        {t('accounts.admin.request.delete.body', {
                            name: request.person.name,
                        })}
                    </p>
                    <p className="text-body text-text-primary">
                        {t('accounts.admin.request.delete.keeps')}
                    </p>
                    <FormField
                        label={t('accounts.admin.request.delete.last3', {
                            phone: request.requester.phoneMasked,
                        })}
                        hint={t('admin_common.step_up.note')}
                        error={errors.last3}
                        required
                        className="max-w-sm"
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="numeric"
                                autoComplete="off"
                                maxLength={3}
                                value={last3}
                                onChange={(event) =>
                                    setLast3(
                                        applyDigits(event.target.value, 'latin')
                                            .replace(/[^0-9]/g, '')
                                            .slice(0, 3),
                                    )
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        variant="danger"
                        icon={Trash2}
                        className="self-start"
                        disabled={last3.length !== 3}
                        loading={busy === 'delete'}
                        onClick={runDeletion}
                    >
                        {t('accounts.admin.request.delete.run')}
                    </Button>
                </AdminCard>
            ) : null}
        </AdminPage>
    );
}
