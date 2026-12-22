// Re-consent at sign-in (FR-ACC-08, plan-WP-07 decision 33, FL-43): a newer version of a sign-up
// document shows what changed and asks again. Declining the required tick signs the person out
// (said plainly first, with the data rights link); declining the optional tick continues.
// WP-08 (plan-WP-08 decisions 24 and 50) adds three things, each from an optional prop, so the
// page is unchanged without them: "AI listening: off (your choice)" for a person who withdrew
// that purpose alone; the pages that stay reachable while the required consent is not current
// (data rights, consent history, devices, sign out); and "Consent needed for {name}" for each
// managed dependant, which opens that dependant's own consent page. A dependant's consent may be
// left for later and nothing is sent for a dependant from this page.
import { Head, Link } from '@inertiajs/react';
import { useId, useState } from 'react';
import { useConsentTicks } from '@/kit/accounts/consent-text';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    ProblemAlert,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useI18n } from '@/kit/i18n/i18n';
import type { RenewConsentPageProps } from '@/types/auth-pages';
import { ConsentDocumentBlock, consentPayload } from './sign-up-consent';

/**
 * What WP-08 adds. NOT in the page contract yet (types/auth-pages.d.ts RenewConsentPageProps):
 * the lead adds these keys when the gate page is wired (plan-WP-08 step 4).
 */
export type RenewConsentAccountsProps = {
    /** AI listening was withdrawn alone and stays off across versions (decision 24). */
    aiListeningOff?: boolean;
    /** Pages without `consent-current` (decision 24); `signOut` is a POST. */
    links?: { consentHistory: string; devices: string; signOut: string };
    /** Each managed dependant whose consent is due, with its own consent page (decision 50). */
    dependantsDue?: { personId: string; name: string; consentUrl: string }[];
};

const linkClass =
    'inline-flex min-h-touch items-center text-body-strong text-text-link underline underline-offset-4';

export default function RenewConsent(
    props: RenewConsentPageProps & RenewConsentAccountsProps,
) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    // Ticks belong to the version of the text shown (useConsentTicks says why).
    const { ticks, setTick } = useConsentTicks(props.documents);
    const [declineOpen, setDeclineOpen] = useState(false);
    const familyId = useId();
    const payload = consentPayload(props.documents, ticks);
    const declinesRequired = props.documents.some(
        (document) => document.required && ticks[document.key] !== true,
    );
    const { links, dependantsDue = [] } = props;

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
                {props.aiListeningOff === true ? (
                    <Alert tone="info" title={t('accounts.renew.ai_off')}>
                        {t('accounts.renew.ai_off_note')}
                    </Alert>
                ) : null}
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
                                setTick(document, checked)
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
                {dependantsDue.length > 0 ? (
                    <section
                        aria-labelledby={familyId}
                        className="flex min-w-0 flex-col gap-2 rounded-md border border-border-default p-4"
                    >
                        <h2 id={familyId} className="text-h2 text-text-primary">
                            {t('accounts.renew.family_title')}
                        </h2>
                        <p className="text-body text-text-secondary">
                            {t('accounts.renew.family_later')}
                        </p>
                        <ul
                            aria-labelledby={familyId}
                            className="flex flex-col"
                        >
                            {dependantsDue.map((person) => (
                                <li key={person.personId}>
                                    <Link
                                        href={person.consentUrl}
                                        className={linkClass}
                                    >
                                        {t('accounts.renew.consent_needed', {
                                            name: person.name,
                                        })}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
                {links ? (
                    <nav
                        aria-label={t('accounts.renew.still_open')}
                        className="flex min-w-0 flex-col gap-1 border-t border-border-default pt-4"
                    >
                        <p className="text-label text-text-secondary">
                            {t('accounts.renew.still_open')}
                        </p>
                        <ul className="flex flex-wrap gap-x-5">
                            <li>
                                <Link
                                    href={props.dataRightsUrl}
                                    className={linkClass}
                                >
                                    {t('accounts.renew.data_rights')}
                                </Link>
                            </li>
                            <li>
                                <Link
                                    href={links.consentHistory}
                                    className={linkClass}
                                >
                                    {t('accounts.renew.consent_history')}
                                </Link>
                            </li>
                            <li>
                                <Link
                                    href={links.devices}
                                    className={linkClass}
                                >
                                    {t('accounts.renew.devices')}
                                </Link>
                            </li>
                        </ul>
                        <Button
                            variant="ghost"
                            className="self-start"
                            disabled={busy}
                            onClick={() => submit(links.signOut)}
                        >
                            {t('accounts.renew.sign_out')}
                        </Button>
                    </nav>
                ) : null}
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
