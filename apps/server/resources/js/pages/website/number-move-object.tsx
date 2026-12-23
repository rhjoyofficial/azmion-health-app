// The old-number objection link (plan-WP-08 decision 37, "The owner is told at once and can
// object"): the SMS to the old number opens this page. Opening it changes nothing, so a link
// preview or a forged link cannot stop a real move; the button POSTs (with CSRF) to the URL from
// the props. The page says first what the button does: the move is stopped, support is told, and
// the account is NOT locked (the owner still holds it). Same frame as WP-07's freeze link page.
import { Head, Link, router } from '@inertiajs/react';
import {
    CircleCheck,
    Link2Off,
    PhoneCall,
    ShieldAlert,
    ShieldQuestion,
} from 'lucide-react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button, buttonVariants } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import type { NumberMoveObjectPageProps } from '@/types/accounts-pages';

export default function NumberMoveObject({
    state,
    actions,
}: NumberMoveObjectPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const [busy, setBusy] = useState(false);
    const confirmUrl = state === 'confirm' ? actions.confirm : null;
    const home = (
        <Link
            href={actions.home}
            className={buttonVariants({ variant: 'secondary' })}
        >
            {t('accounts.number_move.home')}
        </Link>
    );

    return (
        <WebsiteLayout>
            <Head title={t('accounts.number_move.title')} />
            <div className="mx-auto flex w-full max-w-lg flex-col gap-6 px-4 py-10">
                {errors.form ? (
                    <Alert tone="danger" announce title={errors.form} />
                ) : null}
                {confirmUrl ? (
                    <section className="flex min-w-0 flex-col gap-5 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                        <h1 className="flex items-start gap-3 text-h1 text-text-primary">
                            <Icon icon={ShieldQuestion} tone="primary" />
                            <span className="min-w-0">
                                {t('accounts.number_move.title')}
                            </span>
                        </h1>
                        <p className="text-body text-text-primary">
                            {t('accounts.number_move.body')}
                        </p>
                        <div className="flex flex-col gap-2">
                            <p className="text-body text-text-secondary">
                                {t('accounts.number_move.if_not')}
                            </p>
                            <ul className="flex list-disc flex-col gap-1 pl-6 text-body text-text-secondary">
                                <li>
                                    {t('accounts.number_move.effect_stopped')}
                                </li>
                                <li>
                                    {t('accounts.number_move.effect_support')}
                                </li>
                                <li>{t('accounts.number_move.effect_open')}</li>
                            </ul>
                        </div>
                        <p className="text-body text-text-secondary">
                            {t('accounts.number_move.if_yes')}
                        </p>
                        <LimitLine sending={busy} />
                        <div className="flex flex-wrap gap-3">
                            <Button
                                variant="danger"
                                loading={busy}
                                onClick={() =>
                                    router.post(
                                        confirmUrl,
                                        {},
                                        {
                                            onStart: () => setBusy(true),
                                            onFinish: () => setBusy(false),
                                        },
                                    )
                                }
                            >
                                {t('accounts.number_move.confirm')}
                            </Button>
                            {home}
                        </div>
                    </section>
                ) : null}
                {state === 'done' ? (
                    <>
                        <h1 className="sr-only">
                            {t('accounts.number_move.title')}
                        </h1>
                        <StateBlock
                            kind="empty"
                            icon={CircleCheck}
                            title={t('accounts.number_move.done_title')}
                            message={t('accounts.number_move.done_body')}
                            action={home}
                        />
                    </>
                ) : null}
                {/* A way back: both sides say the account is theirs, so the press stops nothing.
                    Support calls both numbers and decides. */}
                {state === 'noted' ? (
                    <>
                        <h1 className="sr-only">
                            {t('accounts.number_move.title')}
                        </h1>
                        <StateBlock
                            kind="empty"
                            icon={PhoneCall}
                            title={t('accounts.number_move.noted_title')}
                            message={t('accounts.number_move.noted_body')}
                            action={
                                <div className="flex flex-col items-center gap-4">
                                    <p className="text-body-strong text-text-primary">
                                        {t('accounts.number_move.noted_next')}
                                    </p>
                                    {home}
                                </div>
                            }
                        />
                    </>
                ) : null}
                {state === 'moved' ? (
                    <>
                        <h1 className="sr-only">
                            {t('accounts.number_move.title')}
                        </h1>
                        <StateBlock
                            kind="empty"
                            icon={ShieldAlert}
                            title={t('accounts.number_move.moved_title')}
                            message={t('accounts.number_move.moved_body')}
                            action={home}
                        />
                    </>
                ) : null}
                {state === 'invalid' || (state === 'confirm' && !confirmUrl) ? (
                    <>
                        <h1 className="sr-only">
                            {t('accounts.number_move.title')}
                        </h1>
                        <StateBlock
                            kind="empty"
                            icon={Link2Off}
                            title={t('accounts.number_move.invalid_title')}
                            message={t('accounts.number_move.invalid_body')}
                            action={home}
                        />
                    </>
                ) : null}
            </div>
        </WebsiteLayout>
    );
}
