// "My payments": all that this login has paid or wanted to pay, newest first. No name of a person, no doctor and nothing about health
// stands here: a family shares the phone, and the payer may have lost the right to see the booking.
import { Head, Link } from '@inertiajs/react';
import { useId } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DateText, MoneyText } from '@/kit/display/text';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { BasketBadge } from '@/kit/money/basket-badge';
import type { MyPaymentRow, MyPaymentsPage } from '@/types/payment-pages';

export default function MyPayments(props: MyPaymentsPage) {
    const { t } = useI18n();
    const list = useAccountList<MyPaymentRow>('payments', {
        ...props.payments,
        links: {},
    });
    const title = t('payments.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="payments"
            actingFor={null}
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('payments.list.empty')}
                        message={t('payments.list.empty_hint')}
                    />
                ) : (
                    <ul
                        aria-label={title}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-4"
                    >
                        {list.rows.map((row) => (
                            <li key={row.id}>
                                <Row row={row} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
                <Link
                    href="/app/wallet"
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('payments.to_wallet_page')}
                </Link>
            </div>
        </AuthWorkArea>
    );
}

function Row({ row }: { row: MyPaymentRow }) {
    const { t, digits, grouping } = useI18n();
    const aboutId = useId();

    return (
        <AccountCard>
            <div id={aboutId} className="flex min-w-0 flex-col gap-1">
                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <MoneyText taka={row.totalTaka} className="text-h2" />
                    <BasketBadge state={row.state} />
                </div>
                <p className="text-body text-text-primary">
                    <DateText value={row.at} mode="datetime" />
                </p>
                {row.backTaka > 0 ? (
                    <p className="text-body text-text-primary">
                        {t('payments.back', {
                            taka: formatMoney(row.backTaka, {
                                digits,
                                grouping,
                            }),
                        })}
                    </p>
                ) : null}
            </div>
            <Button
                asChild
                variant="secondary"
                className={`${wrapButton} self-start`}
            >
                <Link href={row.url} aria-describedby={aboutId}>
                    {t('payments.list.open')}
                </Link>
            </Button>
        </AccountCard>
    );
}
