// What is still to pay for one person (plan-WP-13 decision 31). It says no reason and no doctor: a family shares the phone.
import { Head, Link } from '@inertiajs/react';
import { useAccountList } from '@/kit/accounts/account-list';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { DueCards } from '@/kit/money/due-cards';
import type { DueRow, DuesPage } from '@/types/payment-pages';

export default function Dues(props: DuesPage) {
    const { t } = useI18n();
    const list = useAccountList<DueRow>('dues', { ...props.dues, links: {} });
    const title = t('payments.dues.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="payments"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('payments.dues.empty')}
                        message={t('payments.dues.empty_hint')}
                    />
                ) : (
                    <>
                        <p className="text-body text-text-secondary">
                            {t('payments.dues.body')}
                        </p>
                        <DueCards rows={list.rows} label={title} />
                    </>
                )}
                {list.footer}
                <Link
                    href={props.walletUrl}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('payments.pay.to_wallet')}
                </Link>
            </div>
        </AuthWorkArea>
    );
}
