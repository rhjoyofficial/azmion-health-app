// The frame of every page of the health records (plan-WP-18, WB-25): the signed-in patient frame, the
// way back, one line on what the page is for, and the place for a refusal of the server. The tab of
// the browser gets ONE fixed word (`documentTitle`): it stays in the history of a phone that a
// family shares, so it never holds a name or the title of a paper. The bar "acting for" names the
// person of THE PAGE (`barName`, from the server) and never the one picked on the home page: under a
// wrong name a paper is saved for the wrong person. It has no "Back to me": that ends a pick.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { useIntoView } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { useUnclaimedLimit } from '@/kit/accounts/limit-line';
import { ProblemAlert, usePageErrors } from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { FailedNote } from '@/kit/feedback/failed';
import type { FailedWrite } from '@/kit/feedback/failed';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { AuthProblem } from '@/types/auth-pages';

export function VaultFrame({
    title,
    documentTitle,
    barName,
    intro,
    backUrl,
    backLabel,
    problem = null,
    failedWrite = 'change',
    dialog,
    children,
}: {
    /** The h1: may name the person or the paper. */
    title: string;
    documentTitle: string;
    /** The person of the page when the viewer acts for them; null = no bar. Required: no page may forget it. */
    barName: string | null;
    intro?: ReactNode;
    backUrl?: string;
    /** Default: back to the health records. */
    backLabel?: string;
    /** The page problem; the request for a second step belongs to its dialog and is not shown. */
    problem?: AuthProblem | null;
    /** What a write outside a dialog does here: it chooses the words when no answer comes. */
    failedWrite?: FailedWrite;
    /** The step-up dialog of `useAccountRun()`. */
    dialog?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const limit = useUnclaimedLimit();
    const shown = problem?.code === 'step_up_required' ? null : problem;
    const refusals = [errors.form, errors.stale_write].filter(
        (words): words is string => Boolean(words),
    );
    // `errors` is a new object after every visit: a second refusal in the same words moves too.
    const refusal = useIntoView(
        refusals.length > 0 ? errors : (shown ?? limit),
    );

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="vault"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
        >
            <Head title={documentTitle} />
            {/* Where a line or a focus leads stands under the fixed page head, with the label above it. */}
            <div className="mx-auto flex w-full max-w-4xl min-w-0 flex-col gap-6 [&_:is([id],[tabindex])]:scroll-mt-36">
                {backUrl ? (
                    <Link
                        href={backUrl}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ArrowLeft} size="sm" />
                        {backLabel ?? t('vault_pages.back')}
                    </Link>
                ) : null}
                {intro ? (
                    <p className="text-body text-text-secondary">{intro}</p>
                ) : null}
                <FailedNote
                    what={failedWrite}
                    look={
                        backUrl
                            ? {
                                  href: backUrl,
                                  label: backLabel ?? t('vault_pages.back'),
                              }
                            : undefined
                    }
                />
                <div ref={refusal} className="flex flex-col gap-4 empty:hidden">
                    <ProblemAlert problem={shown} surface="patient_web" />
                    {refusals.map((words) => (
                        <Alert
                            key={words}
                            tone="danger"
                            announce
                            title={words}
                        />
                    ))}
                    {limit ? <Alert tone="danger" title={limit} /> : null}
                </div>
                {children}
            </div>
            {dialog}
        </AuthWorkArea>
    );
}
