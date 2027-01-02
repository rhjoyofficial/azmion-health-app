// AD-11 one application (plan-WP-11 decisions 11, 14, 16, 20, 21; R9; group B; no Figma frame yet, built from the kit).
// An approval lets somebody treat patients, so the page puts what a reviewer must look at above the decision, and says
// what an approval still needs. It hides nothing the server sent and decides nothing: the server asks every rule again.
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import { ApprovalReviews } from '@/kit/doctors/approval-reviews';
import { CredentialRow, NumberMatch } from '@/kit/doctors/credential-row';
import { DoctorIdentity } from '@/kit/doctors/doctor-identity';
import { ChangedMeanwhile, RestOfErrors } from '@/kit/doctors/form-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DoctorApplicationPageProps,
    ReviewCredential,
} from '@/types/doctors-pages';
import {
    CredentialJudge,
    emptyJudgement,
    judgementProblems,
    sentJudgement,
} from '../doctors/credential-judge';
import type { Judgement } from '../doctors/credential-judge';
import { STATUS_TONE, isWaiting } from '../doctors/marks';

type Decision = 'approve' | 'request_changes' | 'reject';

const LONGEST = 500;

export default function DoctorApplicationShow(
    props: DoctorApplicationPageProps,
) {
    const { applicant, actions } = props;
    const { t, locale } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [isStarting, setIsStarting] = useState(false);
    const name = [applicant.title, applicant.fullName]
        .filter(Boolean)
        .join(' ');
    const showsOtherNumber = props.credentials.some(
        (row) => row.numberMatch === 'other',
    );

    const start = () => {
        setIsStarting(true);
        router.visit(actions.startReview ?? '', {
            method: 'post',
            data: { version: props.version },
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onFinish: () => setIsStarting(false),
        });
    };

    return (
        <AdminPage
            title={name}
            back={{
                href: actions.back,
                label: t('doctors_admin.applications.back'),
            }}
            dialog={dialog}
        >
            <ChangedMeanwhile />
            {props.isOwnApplication ? (
                <Alert tone="info" title={t('doctors_admin.own.title')}>
                    {t('doctors_admin.own.body')}
                </Alert>
            ) : null}
            {props.hasNumberClash ? (
                <Alert tone="danger" title={t('doctors_admin.clash.title')}>
                    {t('doctors_admin.clash.body')}
                </Alert>
            ) : null}
            {props.missingDocuments.length > 0 ? (
                <Alert tone="warning" title={t('doctors_admin.missing.title')}>
                    <p>{t('doctors_admin.missing.body')}</p>
                    <ul className="list-disc pl-5">
                        {props.missingDocuments.map((document) => (
                            <li key={document.typeCode}>
                                {document.typeName[locale]}
                            </li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
            {props.isConsentCurrent ? null : (
                <Alert tone="warning" title={t('doctors_admin.consent.title')}>
                    {t('doctors_admin.consent.body')}
                </Alert>
            )}

            <AdminCard
                title={t('doctors_admin.facts.title')}
                actions={
                    actions.startReview === null ? null : (
                        <Button loading={isStarting} onClick={start}>
                            {t('doctors_admin.start')}
                        </Button>
                    )
                }
            >
                <span className="flex flex-wrap items-center gap-2">
                    <Badge tone={STATUS_TONE[props.status]}>
                        {t(`doctors_common.status.${props.status}`)}
                    </Badge>
                    {applicant.isSample ? (
                        <Badge tone="sample">{t('common.badge.sample')}</Badge>
                    ) : null}
                </span>
                {actions.startReview === null ? null : (
                    <p className="text-small text-text-secondary">
                        {t('doctors_admin.start.hint')}
                    </p>
                )}
                <dl className="grid gap-4 sm:grid-cols-3">
                    <Fact label={t('doctors_admin.identity.bmdc')}>
                        <span className="text-mono">
                            {applicant.bmdcNumber}
                        </span>
                        {showsOtherNumber ? (
                            <NumberMatch match="other" />
                        ) : null}
                    </Fact>
                    {props.submittedAt === null ? null : (
                        <Fact label={t('doctors_admin.facts.sent')}>
                            {format.dateTime(props.submittedAt)}
                        </Fact>
                    )}
                    {props.isOwnApplication ||
                    (props.reviewerName === null &&
                        !isWaiting(props.status)) ? null : (
                        <Fact label={t('doctors_admin.facts.reviewer')}>
                            {props.reviewerName ??
                                t('doctors_admin.reviewer.none')}
                        </Fact>
                    )}
                </dl>
                {actions.resetSecondStep === null ? null : (
                    <Button variant="secondary" asChild>
                        <Link href={actions.resetSecondStep}>
                            {t('doctors_admin.account.open')}
                        </Link>
                    </Button>
                )}
            </AdminCard>

            <AdminCard title={t('doctors_admin.identity.title')}>
                <DoctorIdentity
                    photoName={applicant.fullName}
                    doctor={{
                        name: applicant.fullName,
                        title: applicant.title,
                        sex: applicant.sex,
                        languages: applicant.languages,
                        bioBn: applicant.bioBn,
                        bioEn: applicant.bioEn,
                        photoUrl: applicant.photoUrl,
                        qualifications: props.qualifications,
                        specialities: props.specialities,
                    }}
                />
            </AdminCard>

            {/* The ticks, the choices and the version they were made on are one: a new version starts them again. */}
            <Review key={props.version} page={props} name={name} run={run} />

            {props.retention === null ? null : (
                <Retention
                    key={`retention-${props.version}`}
                    retention={props.retention}
                    version={props.version}
                    run={run}
                />
            )}

            {props.isOwnApplication ? null : (
                <AdminCard title={t('doctors_admin.reviews.title')}>
                    <ApprovalReviews reviews={props.reviews} />
                </AdminCard>
            )}
        </AdminPage>
    );
}

/** The documents and the decision: one form, because a decision carries a choice for each document that waits. */
function Review({
    page,
    name,
    run,
}: {
    page: DoctorApplicationPageProps;
    name: string;
    run: RunAction;
}) {
    const { t } = useI18n();
    const { actions, checklist, credentials, secondApproval } = page;
    const [version] = useState(page.version);
    const [judgements, setJudgements] = useState<Record<string, Judgement>>({});
    const [ticks, setTicks] = useState<string[]>([]);
    const [decision, setDecision] = useState<Decision | null>(null);
    const [reason, setReason] = useState('');
    const [isShowingProblems, setIsShowingProblems] = useState(false);
    const [isAsking, setIsAsking] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const canDecide = actions.decide !== null;
    const waiting = credentials.filter((row) => row.status === 'pending');
    const judgementOf = (row: ReviewCredential) =>
        judgements[row.id] ?? emptyJudgement(row);
    const judged = waiting.filter((row) => judgementOf(row).decision !== null);
    // An approval needs every document decided; the other two may leave one open.
    const mustJudge = decision === 'approve' ? waiting : judged;
    const isJudgedWrong = mustJudge.some(
        (row) =>
            Object.keys(judgementProblems(row, judgementOf(row), t)).length > 0,
    );
    // The registration that stands after this decision: one accepted now takes the place of the older one.
    const accepting = judged.filter(
        (row) =>
            row.typeCode === 'bmdc_registration' &&
            judgementOf(row).decision === 'verified',
    );
    const hasOtherNumber = (
        accepting.length > 0
            ? accepting
            : credentials.filter((row) => row.status === 'verified')
    ).some((row) => row.numberMatch === 'other');
    const hasAllTicks = checklist.every((item) => ticks.includes(item.key));
    const needsReason = decision !== null && decision !== 'approve';
    const isReasonMissing = needsReason && reason.trim() === '';
    const open =
        decision === 'approve'
            ? [
                  page.missingDocuments.length > 0
                      ? t('doctors_admin.decide.open.missing')
                      : null,
                  page.isConsentCurrent
                      ? null
                      : t('doctors_admin.decide.open.consent'),
                  judged.length < waiting.length
                      ? t('doctors_admin.decide.open.documents')
                      : null,
                  hasOtherNumber ? t('doctors_admin.decide.open.number') : null,
                  hasAllTicks ? null : t('doctors_admin.decide.open.ticks'),
              ].filter((text): text is string => text !== null)
            : [];

    const ask = () => {
        setIsShowingProblems(true);

        if (
            decision !== null &&
            open.length === 0 &&
            !isJudgedWrong &&
            !isReasonMissing
        ) {
            setIsAsking(true);
        }
    };
    const close = () => setIsAsking(false);
    const send = () => {
        setIsBusy(true);
        setErrors({});
        run(
            {
                method: 'post',
                url: actions.decide?.url ?? '',
                data: {
                    decision,
                    checklist: ticks,
                    credentials: judged.map((row) => ({
                        id: row.id,
                        ...sentJudgement(row, judgementOf(row)),
                    })),
                    ...(needsReason ? { reason: reason.trim() } : {}),
                    version,
                },
            },
            {
                onSuccess: close,
                onDeferred: close,
                onError: (refused) => {
                    close();
                    setErrors(refused);
                },
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <>
            <AdminCard
                title={t('doctors_admin.credentials.title')}
                description={t('doctors_admin.file.watched')}
            >
                {credentials.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('doctors_admin.credentials.none')}
                    </p>
                ) : (
                    credentials.map((row) => (
                        <CredentialRow
                            key={row.id}
                            credential={row}
                            onRenew={() =>
                                new Promise<void>((over) => {
                                    router.reload({
                                        only: ['credentials'],
                                        onFinish: () => over(),
                                    });
                                })
                            }
                        >
                            {canDecide && row.status === 'pending' ? (
                                <CredentialJudge
                                    credential={row}
                                    judgement={judgementOf(row)}
                                    onChange={(judgement) =>
                                        setJudgements((all) => ({
                                            ...all,
                                            [row.id]: judgement,
                                        }))
                                    }
                                    problems={
                                        isShowingProblems &&
                                        mustJudge.includes(row)
                                            ? judgementProblems(
                                                  row,
                                                  judgementOf(row),
                                                  t,
                                              )
                                            : {}
                                    }
                                    disabled={isBusy}
                                />
                            ) : null}
                        </CredentialRow>
                    ))
                )}
            </AdminCard>

            {canDecide ? (
                <>
                    <AdminCard
                        title={t('doctors_admin.checklist.title')}
                        description={t('doctors_admin.checklist.description')}
                    >
                        <div className="flex flex-col gap-3">
                            {checklist.map((item) => (
                                <Checkbox
                                    key={item.key}
                                    label={item.text}
                                    checked={ticks.includes(item.key)}
                                    disabled={isBusy}
                                    onCheckedChange={(checked) =>
                                        setTicks((all) =>
                                            checked === true
                                                ? [...all, item.key]
                                                : all.filter(
                                                      (key) => key !== item.key,
                                                  ),
                                        )
                                    }
                                />
                            ))}
                        </div>
                    </AdminCard>
                    <AdminCard title={t('doctors_admin.decide.title')}>
                        <RestOfErrors
                            errors={errors}
                            title={t('doctors_admin.decide.failed')}
                        />
                        {secondApproval === null ? null : (
                            <Alert
                                tone="info"
                                title={t('doctors_admin.second.title')}
                            >
                                {secondApproval.isFirstApprover
                                    ? t('doctors_admin.second.mine')
                                    : secondApproval.firstApprovedBy === null
                                      ? t('doctors_admin.second.none')
                                      : t('doctors_admin.second.first', {
                                            name: secondApproval.firstApprovedBy,
                                        })}
                                {secondApproval.isFirstApprover ? null : (
                                    <FirstChoices
                                        choices={secondApproval.firstChoices}
                                        credentials={credentials}
                                    />
                                )}
                            </Alert>
                        )}
                        <RadioGroup<Decision>
                            label={t('doctors_admin.decide.label')}
                            value={decision ?? undefined}
                            onChange={setDecision}
                            disabled={isBusy}
                            options={(
                                [
                                    'approve',
                                    'request_changes',
                                    'reject',
                                ] as const
                            ).map((value) => ({
                                value,
                                label: t(`doctors_admin.decide.${value}`),
                                hint: t(`doctors_admin.decide.${value}.hint`),
                            }))}
                        />
                        {needsReason ? (
                            <FormField
                                label={t('doctors_admin.decide.reason')}
                                hint={t('doctors_admin.judge.reads')}
                                error={
                                    isShowingProblems && isReasonMissing
                                        ? t(
                                              'doctors_admin.decide.reason_missing',
                                          )
                                        : undefined
                                }
                                disabled={isBusy}
                                required
                            >
                                {(control) => (
                                    <Textarea
                                        {...control}
                                        maxLength={LONGEST}
                                        value={reason}
                                        onChange={(event) =>
                                            setReason(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                        ) : null}
                        {open.length === 0 ? null : (
                            <Alert
                                tone="warning"
                                title={t('doctors_admin.decide.open.title')}
                                announce={isShowingProblems}
                            >
                                <ul className="list-disc pl-5">
                                    {open.map((text) => (
                                        <li key={text}>{text}</li>
                                    ))}
                                </ul>
                            </Alert>
                        )}
                        <Button
                            className="self-start"
                            disabled={decision === null}
                            onClick={ask}
                        >
                            {t('doctors_admin.decide.save')}
                        </Button>
                    </AdminCard>
                </>
            ) : null}
            {decision === null ? null : (
                <ConfirmDialog
                    open={isAsking}
                    onOpenChange={setIsAsking}
                    title={t(`doctors_admin.decide.confirm.${decision}`, {
                        name,
                    })}
                    description={
                        decision === 'approve'
                            ? secondApproval !== null &&
                              secondApproval.firstApprovedBy === null
                                ? t(
                                      'doctors_admin.decide.confirm.approve.first',
                                  )
                                : t('doctors_admin.decide.confirm.approve.body')
                            : decision === 'reject'
                              ? t('doctors_admin.decide.confirm.reject.body')
                              : undefined
                    }
                    tone={decision === 'reject' ? 'danger' : 'confirm'}
                    confirmLabel={t(`doctors_admin.decide.${decision}`)}
                    busy={isBusy}
                    onConfirm={send}
                />
            )}
        </>
    );
}

/** What the first person chose: it counts for each document this reader leaves out, with these dates. */
function FirstChoices({
    choices,
    credentials,
}: {
    choices: NonNullable<
        DoctorApplicationPageProps['secondApproval']
    >['firstChoices'];
    credentials: ReviewCredential[];
}) {
    const { t, locale } = useI18n();
    const format = useFormat();

    if (choices.length === 0) {
        return null;
    }

    return (
        <ul className="list-disc pl-5">
            {choices.map((choice) => {
                const facts = [
                    credentials.find((row) => row.id === choice.credentialId)
                        ?.typeName[locale],
                    choice.issuedOn === null
                        ? null
                        : `${t('doctors_admin.credential.issued')} ${format.date(choice.issuedOn)}`,
                    choice.expiresOn === null
                        ? null
                        : `${t('doctors_admin.credential.expires')} ${format.date(choice.expiresOn)}`,
                ].filter(Boolean);

                return (
                    <li key={choice.credentialId}>
                        {`${t(`doctors_admin.second.first_choice.${choice.decision}`)}: ${facts.join(', ')}`}
                    </li>
                );
            })}
        </ul>
    );
}

/** The days of a rejected application (decision 11): shown always, changed with a reason and a fresh second step. */
function Retention({
    retention,
    version: shownVersion,
    run,
}: {
    retention: NonNullable<DoctorApplicationPageProps['retention']>;
    version: string;
    run: RunAction;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [version] = useState(shownVersion);
    const [isEditing, setIsEditing] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [reapply, setReapply] = useState<Typed>(NOTHING);
    const [erase, setErase] = useState<Typed>(NOTHING);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const isWrong = (day: Typed) =>
        day.value === null && day.text.trim() !== '';

    const close = () => {
        setIsEditing(false);
        setReapply(NOTHING);
        setErase(NOTHING);
    };

    return (
        <AdminCard
            title={t('doctors_admin.retention.title')}
            actions={
                <Button
                    variant="secondary"
                    onClick={() => {
                        setErrors({});
                        setIsEditing(true);
                    }}
                >
                    {t('doctors_admin.retention.edit')}
                </Button>
            }
        >
            <RestOfErrors errors={errors} />
            <dl className="grid gap-4 sm:grid-cols-3">
                <Fact label={t('doctors_admin.retention.rejected')}>
                    {format.date(retention.rejectedAt)}
                </Fact>
                <Fact label={t('doctors_admin.retention.reapply')}>
                    {format.date(retention.reapplyFrom)}
                </Fact>
                <Fact label={t('doctors_admin.retention.erase')}>
                    {format.date(retention.eraseAfter)}
                </Fact>
            </dl>
            {retention.notErasedYet ? (
                <p className="text-body text-text-primary">
                    {t('doctors_admin.retention.not_erased_yet')}
                </p>
            ) : null}
            {retention.changed === null ? null : (
                <p className="text-body break-words text-text-secondary">
                    {t('doctors_admin.retention.changed', {
                        name: retention.changed.by,
                        reason: retention.changed.reason,
                    })}
                </p>
            )}
            <ConfirmDialog
                open={isEditing}
                onOpenChange={(next) => (next ? setIsEditing(true) : close())}
                title={t('doctors_admin.retention.edit')}
                description={t('doctors_admin.retention.edit.hint')}
                confirmLabel={t('doctors_admin.retention.save')}
                reasonRequired={{ minLength: 1, maxLength: LONGEST }}
                busy={isBusy}
                onConfirm={(reason) => {
                    if (isWrong(reapply) || isWrong(erase)) {
                        return;
                    }

                    setIsBusy(true);
                    run(
                        {
                            method: 'put',
                            url: retention.save.url,
                            data: {
                                ...(reapply.value === null
                                    ? {}
                                    : { reapply_allowed_from: reapply.value }),
                                ...(erase.value === null
                                    ? {}
                                    : { erase_after: erase.value }),
                                reason,
                                version,
                            },
                        },
                        {
                            onSuccess: close,
                            onDeferred: close,
                            onError: (refused) => {
                                close();
                                setErrors(refused);
                            },
                            onFinish: () => setIsBusy(false),
                        },
                    );
                }}
            >
                <div className="flex flex-col gap-4">
                    <FormField
                        label={t('doctors_admin.retention.edit.reapply')}
                        error={reapply.error}
                        optional
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                onValueChange={setReapply}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('doctors_admin.retention.edit.erase', {
                            date: format.date(retention.latestEraseAfter),
                        })}
                        error={erase.error}
                        optional
                    >
                        {(control) => (
                            <DateInput {...control} onValueChange={setErase} />
                        )}
                    </FormField>
                </div>
            </ConfirmDialog>
        </AdminCard>
    );
}

type Typed = { value: string | null; text: string; error?: string };

const NOTHING: Typed = { value: null, text: '' };

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}
