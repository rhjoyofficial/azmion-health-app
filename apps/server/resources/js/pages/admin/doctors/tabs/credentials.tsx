// AD-12, tab "credentials" (plan-WP-11). Owner: group B. The documents of a doctor, and the decision about a new one
// (decisions 14 and 16). A renewal is decided here, one document at a time, each with its own version.
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { CredentialRow } from '@/kit/doctors/credential-row';
import {
    ChangedMeanwhile,
    PATCH,
    RestOfErrors,
} from '@/kit/doctors/form-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { DoctorCredentialsTab } from '@/types/doctors-pages';
import {
    CredentialJudge,
    emptyJudgement,
    judgementProblems,
    sentJudgement,
} from '../credential-judge';
import type { DoctorTabProps } from './registry';

type Credential = DoctorCredentialsTab['credentials'][number];

export default function CredentialsTab({
    data,
}: DoctorTabProps<'credentials'>) {
    const { t, locale } = useI18n();
    const { run, dialog } = useAdminRun();

    return (
        <div className="flex flex-col gap-6">
            <ChangedMeanwhile />
            {data.missingDocuments.length === 0 ? null : (
                <Alert tone="warning" title={t('doctors_admin.missing.title')}>
                    <p>{t('doctors_admin.missing.doctor.body')}</p>
                    <ul className="list-disc pl-5">
                        {data.missingDocuments.map((document) => (
                            <li key={document.typeCode}>
                                {document.typeName[locale]}
                            </li>
                        ))}
                    </ul>
                </Alert>
            )}
            {data.credentials.some((row) => row.numberMatch === 'other') ? (
                <Alert tone="danger" title={t('doctors_admin.match.title')}>
                    {t('doctors_admin.match.body')}
                </Alert>
            ) : null}
            {data.afterEnd === null ? null : <AfterEnd left={data.afterEnd} />}
            <AdminCard
                title={t('doctors_admin.credentials.title')}
                description={t('doctors_admin.file.watched')}
            >
                {data.credentials.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('doctors_admin.credentials.none')}
                    </p>
                ) : (
                    data.credentials.map((credential) => (
                        <CredentialRow
                            key={credential.id}
                            credential={credential}
                            onRenew={() =>
                                new Promise<void>((over) => {
                                    router.reload({
                                        only: ['credentials'],
                                        onFinish: () => over(),
                                    });
                                })
                            }
                        >
                            {credential.decide === null ? null : (
                                <Decide
                                    // A new version starts the choice again: it was made on what stood there before.
                                    key={credential.version}
                                    credential={credential}
                                    run={run}
                                />
                            )}
                            {credential.correctDates === null ? null : (
                                <CorrectDates
                                    credential={credential}
                                    save={credential.correctDates}
                                    run={run}
                                />
                            )}
                        </CredentialRow>
                    ))
                )}
                {data.older === null ? null : (
                    <Link
                        href={data.older.url}
                        preserveScroll
                        className="self-start text-text-link underline underline-offset-4"
                    >
                        {t('doctors_admin.credentials.older', {
                            count: data.older.count,
                        })}
                    </Link>
                )}
            </AdminCard>
            {dialog}
        </div>
    );
}

/** The work that stands after the last day of the registration: a person gives it to another doctor. */
function AfterEnd({
    left,
}: {
    left: NonNullable<DoctorCredentialsTab['afterEnd']>;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const span = (row: { startsAt: string; endsAt: string }) =>
        t('doctors_admin.status.shift', {
            date: format.date(row.startsAt),
            from: format.time(row.startsAt),
            to: format.time(row.endsAt),
        });
    const more = left.slotCount - left.slots.length;

    return (
        <Alert tone="warning" title={t('doctors_admin.after_end.title')}>
            <p>
                {left.until === null
                    ? t('doctors_admin.after_end.body.none')
                    : t('doctors_admin.after_end.body', {
                          date: format.date(left.until),
                      })}
            </p>
            {left.slotCount === 0 ? null : (
                <>
                    <p>{t('doctors_admin.after_end.slots')}</p>
                    <ul className="list-disc pl-5">
                        {left.slots.map((slot) => (
                            <li key={slot.id}>{span(slot)}</li>
                        ))}
                    </ul>
                    {more > 0 ? (
                        <p>
                            {t('doctors_admin.after_end.more', { count: more })}
                        </p>
                    ) : null}
                </>
            )}
            {left.shifts.length === 0 ? null : (
                <>
                    <p>{t('doctors_admin.after_end.shifts')}</p>
                    <ul className="flex flex-col gap-1">
                        {left.shifts.map((shift) => (
                            <li
                                key={shift.id}
                                className="flex flex-wrap items-center gap-x-3"
                            >
                                {span(shift)}
                                {shift.rosterUrl === null ? null : (
                                    <Link
                                        href={shift.rosterUrl}
                                        className="text-text-link underline underline-offset-4"
                                    >
                                        {t('doctors_admin.status.shift.open')}
                                    </Link>
                                )}
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Alert>
    );
}

/** A day of an accepted document that was typed wrong: a reason, a fresh second step, and the version it opened with. */
function CorrectDates({
    credential,
    save,
    run,
}: {
    credential: Credential;
    save: NonNullable<Credential['correctDates']>;
    run: RunAction;
}) {
    const { t, locale } = useI18n();
    const [opened, setOpened] = useState<Credential | null>(null);
    const [days, setDays] = useState(() => emptyJudgement(credential));
    const [isShowingProblems, setIsShowingProblems] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const problems =
        opened === null
            ? {}
            : judgementProblems(opened, { ...days, decision: 'verified' }, t);
    const shown = isShowingProblems ? problems : {};
    const close = () => setOpened(null);

    const send = (reason?: string) => {
        setIsShowingProblems(true);

        if (opened === null || Object.keys(problems).length > 0) {
            return;
        }

        setIsBusy(true);
        run(
            {
                method: PATCH,
                url: save.url,
                data: {
                    ...(days.issuedOn.value === null
                        ? {}
                        : { issued_on: days.issuedOn.value }),
                    ...(days.expiresOn.value === null
                        ? {}
                        : { expires_on: days.expiresOn.value }),
                    reason,
                    version: opened.version,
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
        <div className="flex flex-col gap-4">
            <RestOfErrors
                errors={errors}
                title={t('doctors_admin.dates.failed')}
            />
            <Button
                variant="secondary"
                className="self-start"
                aria-label={t('doctors_admin.dates.correct.name', {
                    name: credential.typeName[locale],
                })}
                onClick={() => {
                    setDays(emptyJudgement(credential));
                    setIsShowingProblems(false);
                    setErrors({});
                    setOpened(credential);
                }}
            >
                {t('doctors_admin.dates.correct')}
            </Button>
            <ConfirmDialog
                open={opened !== null}
                onOpenChange={(next) => (next ? undefined : close())}
                title={t('doctors_admin.dates.correct')}
                description={t('doctors_admin.dates.hint')}
                confirmLabel={t('doctors_admin.dates.save')}
                reasonRequired={{ minLength: 1, maxLength: 500 }}
                busy={isBusy}
                onConfirm={send}
            >
                <div className="flex flex-col gap-4">
                    <FormField
                        label={t('doctors_admin.credential.issued')}
                        error={shown.issuedOn}
                        optional
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                defaultValue={days.issuedOn.value}
                                onValueChange={(issuedOn) =>
                                    setDays((all) => ({ ...all, issuedOn }))
                                }
                            />
                        )}
                    </FormField>
                    {opened?.hasExpiry || opened?.expiresOn ? (
                        <FormField
                            label={t('doctors_admin.credential.expires')}
                            error={shown.expiresOn}
                            required
                        >
                            {(control) => (
                                <DateInput
                                    {...control}
                                    defaultValue={days.expiresOn.value}
                                    onValueChange={(expiresOn) =>
                                        setDays((all) => ({
                                            ...all,
                                            expiresOn,
                                        }))
                                    }
                                />
                            )}
                        </FormField>
                    ) : null}
                </div>
            </ConfirmDialog>
        </div>
    );
}

function Decide({
    credential: shown,
    run,
}: {
    credential: Credential;
    run: RunAction;
}) {
    const { t, locale } = useI18n();
    const [credential] = useState(shown);
    const [judgement, setJudgement] = useState(() => emptyJudgement(shown));
    const [isShowingProblems, setIsShowingProblems] = useState(false);
    const [isAsking, setIsAsking] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const problems = judgementProblems(credential, judgement, t);
    const close = () => setIsAsking(false);

    const send = () => {
        setIsBusy(true);
        setErrors({});
        run(
            {
                method: 'post',
                url: credential.decide?.url ?? '',
                data: {
                    ...sentJudgement(credential, judgement),
                    version: credential.version,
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
        <div className="flex flex-col gap-4">
            <RestOfErrors
                errors={errors}
                title={t('doctors_admin.decide.failed')}
            />
            <CredentialJudge
                credential={credential}
                judgement={judgement}
                onChange={setJudgement}
                problems={isShowingProblems ? problems : {}}
                disabled={isBusy}
            />
            <Button
                className="self-start"
                disabled={judgement.decision === null}
                onClick={() => {
                    setIsShowingProblems(true);

                    if (Object.keys(problems).length === 0) {
                        setIsAsking(true);
                    }
                }}
            >
                {t('doctors_admin.judge.save')}
            </Button>
            {judgement.decision === null ? null : (
                <ConfirmDialog
                    open={isAsking}
                    onOpenChange={setIsAsking}
                    title={t(
                        `doctors_admin.judge.confirm.${judgement.decision}`,
                    )}
                    description={credential.typeName[locale]}
                    confirmLabel={t(
                        `doctors_admin.judge.${judgement.decision}`,
                    )}
                    tone={
                        judgement.decision === 'rejected' ? 'danger' : 'confirm'
                    }
                    busy={isBusy}
                    onConfirm={send}
                />
            )}
        </div>
    );
}
