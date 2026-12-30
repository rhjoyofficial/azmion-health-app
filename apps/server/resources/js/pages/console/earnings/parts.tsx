// What the two pages about the own money of a doctor share: the frame with its refusals, and the name of
// a way to be paid.
import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    ProblemAlert,
    problemOfPage,
    usePageErrors,
} from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { AuthProblem } from '@/types/auth-pages';
import type { PayoutMethod } from '@/types/earnings-pages';

export function EarningsFrame({
    title,
    problem,
    dialog,
    children,
}: {
    title: string;
    problem: AuthProblem | null;
    dialog: ReactNode;
    children: ReactNode;
}) {
    const errors = usePageErrors();
    const words = errors.form ?? errors.stale_write;

    return (
        <AuthWorkArea surface="console" title={title} activeKey="earnings">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <ProblemAlert
                    problem={problemOfPage(problem)}
                    surface="console"
                />
                {words === undefined ? null : (
                    <Alert tone="danger" title={words} announce />
                )}
                {children}
            </div>
            {dialog}
        </AuthWorkArea>
    );
}

/** The bank by its own name, bKash and Nagad in the language of the page. */
export function useProviderName(): (
    method: PayoutMethod,
    provider: string,
) => string {
    const { t } = useI18n();

    return (method, provider) =>
        method === 'mfs' ? t(`earnings.wallet.${provider}`) : provider;
}
