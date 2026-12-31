// PA-70, the list: what was ordered at partners for one person, the newest first. The server pages it.
import { Head, Link } from '@inertiajs/react';
import { useId } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { MoneyText } from '@/kit/display/text';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { OrderListPage, OrderRow } from '@/types/service-pages';
import { OrderBadge, VisitText } from './parts';

export default function OrderList(props: OrderListPage) {
    const { t } = useI18n();
    const list = useAccountList<OrderRow>('orders', props.orders);
    const title = t('services.list.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="orders"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <Button asChild className={`${wrapButton} self-start`}>
                    <Link href={props.orderUrl}>{t('services.list.new')}</Link>
                </Button>
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('services.list.empty')}
                        message={t('services.list.empty_hint')}
                    />
                ) : (
                    <ul
                        aria-label={title}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-4"
                    >
                        {list.rows.map((row) => (
                            <li key={row.order.id}>
                                <OrderCard row={row} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
            </div>
        </AuthWorkArea>
    );
}

function OrderCard({ row }: { row: OrderRow }) {
    const { t, digits } = useI18n();
    const { order } = row;
    const headingId = useId();

    return (
        <AccountCard>
            <div className="flex flex-wrap items-center gap-2">
                <OrderBadge order={order} />
            </div>
            <h2 id={headingId} className="text-h2 text-text-primary">
                {t(`services.kind.${order.kind}`)}
            </h2>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                {order.partner === null ? null : <p>{order.partner}</p>}
                {order.visitFrom === null ? null : (
                    <p>
                        <VisitText from={order.visitFrom} to={order.visitTo} />
                    </p>
                )}
                {order.totalTaka === null ? null : (
                    <p>
                        <MoneyText taka={order.totalTaka} />
                    </p>
                )}
                {order.payBy === null ? null : (
                    <p className="text-body-strong">
                        {t('services.show.pay_by', {
                            time: formatDateTime(order.payBy, { digits }),
                        })}
                    </p>
                )}
                {order.moneyBack === null ? null : (
                    <p className="text-body-strong">
                        {t(`services.show.money.${order.moneyBack}`)}
                    </p>
                )}
            </div>
            <Button
                asChild
                variant={order.payBy === null ? 'secondary' : 'primary'}
                className={`${wrapButton} self-start`}
            >
                <Link href={row.url} aria-describedby={headingId}>
                    {t('services.list.open', { number: order.number })}
                </Link>
            </Button>
        </AccountCard>
    );
}
