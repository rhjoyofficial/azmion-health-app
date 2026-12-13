// Re-consent at sign-in (FR-ACC-08, plan-WP-07 decision 33, FL-43): a newer version of a sign-up
// document shows what changed and asks again. Declining the required tick signs the person out
// (said plainly first, with the data rights link); declining the optional tick continues.
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    ProblemAlert,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useI18n } from '@/kit/i18n/i18n';
import type { RenewConsentPageProps } from '@/types/auth-pages';
import { ConsentDocumentBlock, consentPayload } from './sign-up-consent';

export default function RenewConsent(props: RenewConsentPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [ticks, setTicks] = useState<Record<string, boolean>>({});
    const [declineOpen, setDeclineOpen] = useState(false);
    const payload = consentPayload(props.documents, ticks);
    const declinesRequired = props.documents.some(
        (document) => document.required && ticks[document.key] !== true,
    );

    return (
        <>
            <Head title={t('auth.renew.title')} />
            <AuthFrame
                surface="patient_web"
                title={t('auth.renew.title')}
                description={t('auth.renew.body')}
            >
                <ProblemAlert problem={props.problem} surface="patient_web" />
                <ErrorSummary errors={errors} focusKey={submits} />
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (declinesRequired) {
                            setDeclineOpen(true);

                            return;
                        }

                        submit(props.actions.submit, payload);
                    }}
                >
                    {props.documents.map((document) => (
                        <ConsentDocumentBlock
                            key={document.key}
                            document={document}
                            checked={ticks[document.key] === true}
                            onCheckedChange={(checked) =>
                                setTicks((all) => ({
                                    ...all,
                                    [document.key]: checked,
                                }))
                            }
                            error={errors[document.key]}
                        >
                            {document.changes.length > 0 ? (
                                <div className="flex flex-col gap-1">
                                    <p className="text-label text-text-primary">
                                        {t('auth.renew.what_changed')}
                                    </p>
                                    <ul className="flex list-disc flex-col gap-1 pl-6 text-body text-text-secondary">
                                        {document.changes.map((change) => (
                                            <li key={change}>{change}</li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}
                        </ConsentDocumentBlock>
                    ))}
                    <Button type="submit" block loading={busy}>
                        {t('auth.continue')}
                    </Button>
                </form>
                <ConfirmDialog
                    open={declineOpen}
                    onOpenChange={setDeclineOpen}
                    tone="danger"
                    title={t('auth.renew.decline_title')}
                    description={
                        <>
                            {t('auth.renew.decline_body')}{' '}
                            <a
                                href={props.dataRightsUrl}
                                className="text-text-link underline"
                            >
                                {t('auth.renew.data_rights')}
                            </a>
                        </>
                    }
                    cancelLabel={t('auth.renew.go_back')}
                    confirmLabel={t('auth.renew.decline_confirm')}
                    busy={busy}
                    onConfirm={() => submit(props.actions.submit, payload)}
                />
            </AuthFrame>
        </>
    );
}
