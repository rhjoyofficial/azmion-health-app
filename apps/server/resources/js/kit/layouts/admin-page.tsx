// The frame of every WP-09 admin page (plan-WP-09 decision 47: "every signed-in admin page uses the
// kit AdminLayout through one AdminPage wrapper (session timeout, step-up dialog, toasts, sample
// ribbon)"). The top bar carries the page's h1; the body starts with the page's one grey line and
// its buttons (Figma page 08 Admin: H1, one line, actions right aligned), then the page.
// The menu is the shared registry `adminNav` (kit README), filtered by `auth.permissions`.
// Writes go through `useAdminRun()`: a write that the server answers with `step_up_required` opens
// the step-up dialog and is sent again once the second step is accepted (plan-WP-07 decision 25).
import { Head, Link, usePage } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { RecoveryCodeBanner } from '@/kit/auth/recovery-code-banner';
import { SessionTimeoutDialog } from '@/kit/auth/session-timeout-dialog';
import { problemOf, problemText } from '@/kit/auth/code-step';
import {
    keepingState,
    needsStepUp,
    sendAction,
    useStepUp,
} from '@/kit/auth/step-up-dialog';
import type { RunAction, RunOptions } from '@/kit/auth/step-up-dialog';
import { FailedNote } from '@/kit/feedback/failed';
import { toast } from '@/kit/feedback/toast';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { adminNav } from '@/kit/navigation/admin-nav';
import { AdminLayout } from '@/kit/layouts/work-area-layouts';
import { useNextPage } from '@/lib/next-page';
import { cn } from '@/lib/utils';
import type { SessionTimeoutProps } from '@/types/auth-pages';

/**
 * The step-up data of an admin page: the shared `stepUp` prop (lead change L-1, SharedStepUp in
 * types/auth.ts), null off the signed-in admin surface, and then no dialog opens.
 */
export type AdminStepUp = {
    url: string;
    method: 'pin' | 'totp';
    minutes: number;
};

type SharedAdmin = {
    auth?: { user?: { name?: string | null } | null } | null;
    sessionTimeout?: SessionTimeoutProps | null;
    stepUp?: AdminStepUp | null;
};

const SECURITY_HREF = '/admin/settings/security';

/** The step-up data the server shares on admin pages, or null. */
export function useAdminStepUp(): AdminStepUp | null {
    const { props } = usePage();

    return (props as unknown as SharedAdmin).stepUp ?? null;
}

/**
 * `run(action)` sends one write (POST, PUT or DELETE) and repeats it after a step-up when the
 * server asks for one. `confirmFirst(goOn)` does the same for a call that answers JSON; it is null
 * on a page without the step-up data. Render `dialog` once (AdminPage does it for its children when given).
 */
export function useAdminRun(): {
    run: RunAction;
    confirmFirst: ((goOn: () => void) => void) | null;
    dialog: ReactNode;
} {
    const { t } = useI18n();
    const stepUp = useAdminStepUp();
    const nextPage = useNextPage();
    const withStepUp = useStepUp({
        stepUpUrl: stepUp?.url ?? '',
        method: stepUp?.method ?? 'pin',
        stepUpMinutes: stepUp?.minutes ?? 0,
    });

    // A refusal can come back as the shared prop `problem` with no field errors at all (the server
    // sends the page back, 303): that is no success. The words stand in a toast, so no page can
    // miss them, and the caller hears them through onError.
    const orRefused = (options: RunOptions): RunOptions => ({
        ...options,
        onSuccess: (page) => {
            const problem = needsStepUp(page) ? null : problemOf(page);

            if (problem === null) {
                options.onSuccess?.(page);

                return;
            }

            const words = problemText(t, problem);

            toast.error(words);
            options.onError?.({ form: words });
        },
    });

    if (stepUp) {
        return {
            run: (action, options = {}) =>
                withStepUp.run(action, orRefused(options)),
            confirmFirst: withStepUp.confirmFirst,
            dialog: withStepUp.dialog,
        };
    }

    const run: RunAction = (action, options = {}) => {
        const { onSuccess, onError, onFinish } = orRefused(options);

        sendAction(
            action,
            nextPage({
                onSuccess: (page: Page) => onSuccess?.(page),
                onError: (errors) => onError?.(errors),
                onFinish: () => onFinish?.(),
                ...keepingState(options),
            }),
        );
    };

    return { run, confirmFirst: null, dialog: null };
}

export type AdminPageProps = {
    /** The page title: the h1 in the top bar and the document title. */
    title: string;
    /** The one grey line under the title. */
    description?: ReactNode;
    /** Page buttons, right aligned (secondary first, the primary last). */
    actions?: ReactNode;
    /** A "Back" link above the line (detail pages). */
    back?: { href: string; label: string };
    /** Forces the active menu item (otherwise found from the URL); `null` marks none. */
    activeKey?: string | null;
    /** The step-up dialog of `useAdminRun()`. */
    dialog?: ReactNode;
    className?: string;
    children: ReactNode;
};

export function AdminPage({
    title,
    description,
    actions,
    back,
    activeKey,
    dialog,
    className,
    children,
}: AdminPageProps) {
    const { t } = useI18n();
    const { props } = usePage();
    const shared = props as unknown as SharedAdmin;
    const session = shared.sessionTimeout ?? null;
    const name = shared.auth?.user?.name ?? t('nav.account.no_name');
    const role = t('auth.role.staff');
    const user = {
        name,
        role,
        // A staff member without a profile name still shows the masked phone (plan-WP-07): the
        // avatar never builds initials from "*******114".
        initials: /\p{L}/u.test(name)
            ? undefined
            : (Array.from(role)[0]?.toLocaleUpperCase() ?? ''),
    };

    return (
        <AdminLayout
            title={title}
            nav={adminNav}
            activeKey={activeKey}
            user={user}
            signOutHref={session?.signOutUrl}
            search={false}
        >
            <Head title={title} />
            <RecoveryCodeBanner securityHref={SECURITY_HREF} className="mb-4" />
            <div
                className={cn(
                    'mx-auto flex w-full max-w-[1200px] flex-col gap-6',
                    className,
                )}
            >
                {back || description || actions ? (
                    <div className="flex flex-col gap-3">
                        {back ? (
                            <Link
                                href={back.href}
                                className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                            >
                                <Icon icon={ArrowLeft} size="sm" />
                                {back.label}
                            </Link>
                        ) : null}
                        {description || actions ? (
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                {description ? (
                                    <p className="max-w-3xl min-w-0 flex-1 text-body text-text-secondary max-sm:basis-full">
                                        {description}
                                    </p>
                                ) : (
                                    <span />
                                )}
                                {actions ? (
                                    <div className="flex flex-wrap items-center gap-3">
                                        {actions}
                                    </div>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                ) : null}
                <FailedNote look={back} />
                {children}
            </div>
            {dialog}
            {session ? <SessionTimeoutDialog {...session} /> : null}
        </AdminLayout>
    );
}

/** A white card with a heading (Figma: the right-hand cards of AD-07, AD-32, AD-38). */
export function AdminCard({
    title,
    description,
    actions,
    headingLevel = 2,
    className,
    children,
}: {
    title?: string;
    description?: ReactNode;
    actions?: ReactNode;
    headingLevel?: 2 | 3;
    className?: string;
    children?: ReactNode;
}) {
    const Heading = headingLevel === 2 ? 'h2' : 'h3';

    return (
        <section
            className={cn(
                'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            {title || actions ? (
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-1">
                        {title ? (
                            <Heading className="text-h2 text-text-primary">
                                {title}
                            </Heading>
                        ) : null}
                        {description ? (
                            <p className="text-small text-text-secondary">
                                {description}
                            </p>
                        ) : null}
                    </div>
                    {actions ? (
                        <div className="flex flex-wrap items-center gap-2">
                            {actions}
                        </div>
                    ) : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}
