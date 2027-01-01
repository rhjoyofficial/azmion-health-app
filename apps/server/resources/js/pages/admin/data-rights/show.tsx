// AD-23 one data rights request (plan-WP-08 decisions 32, 33, 35). The one WP-08 admin page that
// may show health words: what the patient wrote and, for a correction, the blood group; the server
// logs every open. Work on it: assign to me, move it to a next status with a note and an outcome,
// fix profile fields of a correction, make a failed export file again. The patient reads the
// outcome: a question, an end and every changed profile field needs one. The correction form and
// the version it sends are one snapshot (kit/data/versioned-form): a visit that brings a newer
// profile never puts the new version beside old values. The page is kept after a stale save too, so
// the note and the outcome are not typed twice; it saves again once the fresh profile is loaded.
// Every refusal is said: at its field, or where the act was started. Accepting a deletion (CR-28)
// switches the account off and deletes nothing: the page says so and to whom it happens, asks for
// the last 3 digits of the masked phone (the last 4 characters of the request id when operations
// opened the request: then the phone is not the person's), and goes through the step-up. A refusal
// comes back under `acceptDeletion`: the message first, then one line per reason. While it is off
// the page shows the last day, the last notice and a stop, and an admin can undo the accept.
import { Link, router, usePage } from '@inertiajs/react';
import {
    History,
    PowerOff,
    RotateCcw,
    Send,
    Undo2,
    UserCheck,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { PersonId } from '@/kit/accounts/person-id';
import { RequestStatus } from '@/kit/accounts/request-status';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import type { Versioned } from '@/kit/data/versioned-form';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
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
/** The reason of an undo (decision 33). */
const UNDO_REASON = { min: 10, max: 300 };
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

/** The correction with the row version it was read at; one snapshot for the form. */
function snapshotOf(correction: Correction | null): Versioned<CorrectionForm> {
    return {
        version: correction?.version ?? null,
        values: formOf(correction),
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
    const lines: unknown[] = Array.isArray(raw)
        ? raw
        : typeof raw === 'string'
          ? raw.split('\n')
          : [];

    return lines
        .filter((line) => typeof line === 'string')
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

/** The fields of the form, which show their own error while the form is there. */
const FORM_FIELDS = [
    'status',
    'note',
    'outcome',
    'name',
    'birth_date',
    'sex',
    'preferred_language',
    'blood_group',
];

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
    const profile = useVersionedForm(snapshotOf(correction), sameValues);
    const fields = profile.typed;
    const [typed, setTyped] = useState('');
    const [reason, setReason] = useState('');
    // What is wrong with the text in the birth date box; it stands for no date then.
    const [dateError, setDateError] = useState<string>();
    const [dateKey, setDateKey] = useState(0);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // Where the last act was started: its refusal is said there.
    const [startedAt, setStartedAt] = useState<'form' | 'page'>('page');
    // The refusal itself can close the request, and then the form is gone.
    const atForm = startedAt === 'form' && actions.update !== null;
    const accept = actions.acceptDeletion ?? null;
    // At most one of the two: what can be undone is not sent again.
    const undo = actions.undoAccept ?? null;
    const again = actions.noticeAgain ?? null;
    const reasoned = undo ?? again;
    const reasonedWords = undo ? 'undo' : 'again';
    const giveUrl = actions.giveToSigner ?? null;
    // The errors that stand somewhere of their own on the page as it is now; OtherErrors says the rest, so
    // a refusal at a field is not lost when its field is gone.
    const shownAtFields = [
        ...(actions.update === null ? [] : FORM_FIELDS),
        ...(accept === null ? [] : ['typed']),
        ...(reasoned === null ? [] : ['reason']),
        ...(giveUrl === null ? [] : ['doctor_of']),
        // The refusal of an accept or an undo stands in its own box above the request.
        'acceptDeletion',
        'undoAccept',
        'noticeAgain',
    ];
    const [busy, setBusy] = useState<
        'update' | 'assign' | 'give' | 'retry' | 'accept' | 'undo' | null
    >(null);
    const [paperNumber, setPaperNumber] = useState('');
    const refusal = [
        ...linesOf(shared.acceptDeletion),
        ...linesOf(shared.undoAccept),
        ...linesOf(shared.noticeAgain),
    ];
    const off = request.switchedOff ?? null;
    const stale =
        typeof shared.stale_write === 'string' ? shared.stale_write : null;
    const corrected = correction !== null && profile.touched;
    // Operations opened it: the phone on the page is not the person's, so the request itself is named.
    const byId = request.origin === 'operations';
    const wanted = byId
        ? request.requestId.slice(-4).toLowerCase()
        : request.requester.phoneMasked.slice(-3);

    const patch = (
        url: string,
        data: Record<string, string | number | boolean | null>,
        kind: 'update' | 'assign' | 'give' | 'retry',
        onSuccess?: (page: { props: unknown }) => void,
    ) => {
        setBusy(kind);
        setErrors({});
        setStartedAt(kind === 'update' ? 'form' : 'page');
        router.visit(url, {
            method: 'patch',
            data,
            preserveScroll: true,
            // Every field that is sent with a version lives in the versioned form.
            preserveState: true,
            onSuccess,
            onError: (failed) => setErrors(errorWords(failed)),
            onFinish: () => setBusy(null),
        });
    };

    const save = () => {
        const problems: Record<string, string> = {};

        if (next === '') {
            problems.status = t('accounts.admin.request.error.status');
        }

        if (outcome.trim() === '') {
            if (next === 'waiting_patient') {
                problems.outcome = t('accounts.admin.request.error.question');
            } else if (next === 'done' || next === 'refused' || corrected) {
                problems.outcome = t('accounts.admin.request.error.outcome');
            }
        }

        if (correction !== null && dateError !== undefined) {
            problems.birth_date = dateError;
        }

        if (corrected && fields.name.trim() === '') {
            problems.name = t('accounts.admin.request.error.name');
        }

        setErrors(problems);

        if (Object.keys(problems).length > 0 || actions.update === null) {
            return;
        }

        patch(
            actions.update,
            {
                status: next,
                note: note.trim(),
                outcome: outcome.trim(),
                ...(corrected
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
                          version: profile.version,
                      }
                    : {}),
            },
            'update',
            (page) => {
                setNext('');
                setNote('');
                setOutcome('');

                if (corrected) {
                    // The server took the correction: go on from what it saved.
                    profile.saved(
                        snapshotOf(
                            (page.props as Partial<DataRequestPageProps>)
                                .correction ?? null,
                        ),
                        fields,
                    );
                }
            },
        );
    };

    const act = (
        kind: 'accept' | 'undo',
        url: string,
        data: Record<string, string>,
        done: () => void,
    ) => {
        setErrors({});
        setStartedAt('page');
        setBusy(kind);
        run(
            { method: 'post', url, data },
            {
                onSuccess: done,
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(null),
            },
        );
    };

    const acceptDeletion = (url: string) => {
        if (typed !== wanted) {
            setErrors({
                typed: byId
                    ? t('accounts.admin.request.delete.last4_error')
                    : t('accounts.admin.request.delete.error', {
                          phone: request.requester.phoneMasked,
                      }),
            });

            return;
        }

        act('accept', url, { typed }, () => setTyped(''));
    };

    const sendWithReason = (url: string) => {
        const why = reason.trim();

        if (why.length < UNDO_REASON.min) {
            setErrors({
                reason: t('accounts.admin.error.reason_short', {
                    min: UNDO_REASON.min,
                }),
            });

            return;
        }

        act('undo', url, { reason: why }, () => setReason(''));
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
        [
            t('accounts.admin.requests.column.asked'),
            format.dateTime(request.createdAt),
        ],
        // An accepted deletion was answered: there is no day to answer by any more.
        ...(off === null
            ? ([
                  [
                      t('accounts.admin.requests.column.due'),
                      format.date(request.dueAt),
                  ],
              ] as [string, string][])
            : ([
                  [
                      t('accounts.admin.request.off.accepted'),
                      format.dateTime(off.acceptedAt),
                  ],
                  [
                      t('accounts.admin.request.off.until'),
                      format.date(off.eraseAfter),
                  ],
                  [
                      t('accounts.admin.request.off.last_notice'),
                      off.lastNoticeAt === null
                          ? t('accounts.admin.request.off.no_notice')
                          : format.dateTime(off.lastNoticeAt),
                  ],
              ] as [string, string][])),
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
    ) => profile.setTyped((current) => ({ ...current, [field]: value }));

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
            {atForm ? null : (
                <OtherErrors errors={errors} fields={shownAtFields} />
            )}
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
            {off?.stopped ? (
                <Alert
                    tone="warning"
                    title={t('accounts.admin.request.off.stopped', {
                        reason: off.stopped.reason,
                    })}
                >
                    {t('accounts.admin.request.off.stopped_since', {
                        date: format.dateTime(off.stopped.at),
                    })}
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
                    <dt className="text-text-secondary">
                        {t('accounts.admin.request.fact.person')}
                    </dt>
                    <dd className="flex min-w-0 flex-col text-text-primary">
                        {request.person.name}
                        <PersonId
                            id={request.person.personId}
                            name={request.person.name}
                        />
                    </dd>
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
            {giveUrl === null ? null : (
                <AdminCard
                    title={t('accounts.admin.request.signer.title')}
                    description={t('accounts.admin.request.signer.description')}
                >
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();

                            if (paperNumber.trim() === '') {
                                setErrors({
                                    doctor_of: t(
                                        'accounts.admin.request.signer.missing',
                                    ),
                                });

                                return;
                            }

                            patch(
                                giveUrl,
                                { doctor_of: paperNumber.trim() },
                                'give',
                                () => setPaperNumber(''),
                            );
                        }}
                    >
                        <FormField
                            label={t('accounts.admin.request.signer.number')}
                            hint={t('accounts.admin.request.signer.hint')}
                            error={errors.doctor_of}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    autoComplete="off"
                                    maxLength={40}
                                    value={paperNumber}
                                    onChange={(event) =>
                                        setPaperNumber(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            type="submit"
                            variant="secondary"
                            className="self-start"
                            loading={busy === 'give'}
                        >
                            {t('accounts.admin.request.signer.give')}
                        </Button>
                    </form>
                </AdminCard>
            )}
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
                                {profile.outdated ? (
                                    <ChangedElsewhere
                                        title={t(
                                            'accounts.admin.request.correction.changed',
                                        )}
                                        onReload={() => {
                                            profile.refill();
                                            setDateError(undefined);
                                            setDateKey((key) => key + 1);
                                        }}
                                    />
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
                                                key={dateKey}
                                                {...control}
                                                value={fields.birthDate}
                                                onValueChange={(result) => {
                                                    setDateError(result.error);
                                                    setField(
                                                        'birthDate',
                                                        result.value,
                                                    );
                                                }}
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
                        {atForm ? (
                            <OtherErrors
                                errors={errors}
                                fields={shownAtFields}
                            />
                        ) : null}
                        <Button
                            type="submit"
                            disabled={profile.outdated}
                            loading={busy === 'update'}
                            className="self-start"
                        >
                            {t('admin_common.save_change')}
                        </Button>
                    </form>
                </AdminCard>
            ) : null}
            {accept ? (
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
                        {t('accounts.admin.request.delete.more')}
                    </p>
                    <p className="text-body text-text-primary">
                        {t('accounts.admin.request.delete.keeps')}
                    </p>
                    {byId ? (
                        <p className="text-body break-all text-text-primary">
                            {t('accounts.admin.request.delete.last4_id', {
                                id: request.requestId,
                            })}
                        </p>
                    ) : null}
                    <FormField
                        label={
                            byId
                                ? t('accounts.admin.request.delete.last4')
                                : t('accounts.admin.request.delete.last3', {
                                      phone: request.requester.phoneMasked,
                                  })
                        }
                        hint={t('admin_common.step_up.note')}
                        error={errors.typed}
                        required
                        className="max-w-sm"
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode={byId ? 'text' : 'numeric'}
                                autoComplete="off"
                                maxLength={wanted.length}
                                value={typed}
                                onChange={(event) =>
                                    setTyped(
                                        applyDigits(event.target.value, 'latin')
                                            .toLowerCase()
                                            .replace(
                                                byId ? /[^0-9a-f]/g : /[^0-9]/g,
                                                '',
                                            )
                                            .slice(0, wanted.length),
                                    )
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        variant="danger"
                        icon={PowerOff}
                        className="self-start"
                        disabled={typed.length !== wanted.length}
                        loading={busy === 'accept'}
                        onClick={() => acceptDeletion(accept)}
                    >
                        {t('accounts.admin.request.delete.run')}
                    </Button>
                </AdminCard>
            ) : null}
            {reasoned ? (
                <AdminCard
                    title={t(`accounts.admin.request.${reasonedWords}.title`)}
                >
                    <p className="text-body text-text-primary">
                        {t(`accounts.admin.request.${reasonedWords}.body`, {
                            name: request.person.name,
                        })}
                    </p>
                    <FormField
                        label={t('accounts.admin.request.undo.reason')}
                        hint={t('accounts.admin.request.undo.hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={UNDO_REASON.max}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        variant="secondary"
                        icon={undo ? Undo2 : Send}
                        className="self-start"
                        loading={busy === 'undo'}
                        onClick={() => sendWithReason(reasoned)}
                    >
                        {t(`accounts.admin.request.${reasonedWords}.title`)}
                    </Button>
                </AdminCard>
            ) : null}
        </AdminPage>
    );
}
