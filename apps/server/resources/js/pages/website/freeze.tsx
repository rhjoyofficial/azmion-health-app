// The "this was not me" freeze link (plan-WP-07 decision 38, R12): opening the link only shows
// this page; the freeze happens on the button (POST with CSRF to the URL from the props), so a
// link preview or a forged link cannot lock anyone out.
import { Head, Link, router } from '@inertiajs/react';
import { CircleCheck, Link2Off, Snowflake } from 'lucide-react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button, buttonVariants } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import type { FreezePageProps } from '@/types/auth-pages';

export default function Freeze({ state, actions }: FreezePageProps) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    /** No answer came: the account may be frozen, and nobody knows. */
    const [isUnknown, setIsUnknown] = useState(false);
    // No frame of a signed-in page listens here (kit/feedback/failed-writes.ts), so this page says it.
    const unanswered = () => {
        setIsUnknown(true);

        return false as const;
    };
    const home = (
        <Link
            href={actions.home}
            className={buttonVariants({ variant: 'secondary' })}
        >
            {t('auth.freeze.home')}
        </Link>
    );

    return (
        <WebsiteLayout>
            <Head title={t('auth.freeze.title')} />
            <div className="mx-auto flex w-full max-w-lg flex-col gap-6 px-4 py-10">
                {state === 'confirm' && actions.confirm ? (
                    <section className="flex flex-col gap-5 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                        <h1 className="flex items-center gap-3 text-h1 text-text-primary">
                            <Icon icon={Snowflake} tone="primary" />
                            {t('auth.freeze.title')}
                        </h1>
                        <p className="text-body text-text-secondary">
                            {t('auth.freeze.body')}
                        </p>
                        <ul className="flex list-disc flex-col gap-1 pl-6 text-body text-text-secondary">
                            <li>{t('auth.freeze.effect_devices')}</li>
                            <li>{t('auth.freeze.effect_locked')}</li>
                            <li>{t('auth.freeze.effect_support')}</li>
                        </ul>
                        <LimitLine sending={busy} />
                        {isUnknown ? (
                            <Alert
                                tone="danger"
                                announce
                                title={t('auth.freeze.unknown_title')}
                            >
                                {t('auth.freeze.unknown_body')}
                            </Alert>
                        ) : null}
                        <div className="flex flex-wrap gap-3">
                            <Button
                                variant="danger"
                                loading={busy}
                                onClick={() => {
                                    if (actions.confirm) {
                                        router.post(
                                            actions.confirm,
                                            {},
                                            {
                                                onStart: () => {
                                                    setBusy(true);
                                                    setIsUnknown(false);
                                                },
                                                onNetworkError: unanswered,
                                                onHttpException: ({ status }) =>
                                                    status >= 500
                                                        ? unanswered()
                                                        : undefined,
                                                onFinish: () => setBusy(false),
                                            },
                                        );
                                    }
                                }}
                            >
                                {t('auth.freeze.confirm')}
                            </Button>
                            {home}
                        </div>
                    </section>
                ) : null}
                {state === 'done' ? (
                    <>
                        <h1 className="sr-only">{t('auth.freeze.title')}</h1>
                        <StateBlock
                            kind="empty"
                            icon={CircleCheck}
                            title={t('auth.freeze.done_title')}
                            message={t('auth.freeze.done_body')}
                            action={home}
                        />
                    </>
                ) : null}
                {state === 'invalid' ||
                (state === 'confirm' && !actions.confirm) ? (
                    <>
                        <h1 className="sr-only">{t('auth.freeze.title')}</h1>
                        <StateBlock
                            kind="empty"
                            icon={Link2Off}
                            title={t('auth.freeze.invalid_title')}
                            message={t('auth.freeze.invalid_body')}
                            action={home}
                        />
                    </>
                ) : null}
            </div>
        </WebsiteLayout>
    );
}
