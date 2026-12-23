// AD-12, tab "credentials" (plan-WP-11). Owner: group B. The documents of a doctor, and the decision about a new one
// (decisions 14 and 16). A renewal is decided here, one document at a time, each with its own version.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { CredentialRow } from '@/kit/doctors/credential-row';
import { RestOfErrors } from '@/kit/doctors/form-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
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
                                router.reload({ only: ['credentials'] })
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
                        </CredentialRow>
                    ))
                )}
            </AdminCard>
            {dialog}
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
