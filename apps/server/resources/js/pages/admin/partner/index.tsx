// AD-62: the orders that were sent to the own partner, in three lists. No name stands here; one order shows whose it is.
import { Link, router, usePage } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { useAccountList } from '@/kit/accounts/account-list';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Tabs } from '@/kit/forms/tabs';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type {
    PartnerOrderRow,
    PartnerOrdersPage,
    PartnerTab,
} from '@/types/service-pages';

const TABS = ['new', 'open', 'over'] as const;

export default function PartnerOrders(props: PartnerOrdersPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { url } = usePage();
    const list = useAccountList<PartnerOrderRow>('orders', props.orders);

    const open = (tab: PartnerTab) => {
        if (tab !== props.tab) {
            router.get(url.split('?')[0], { tab });
        }
    };

    const rows = list.failed ? (
        <StateBlock kind="error" onRetry={list.retry} />
    ) : list.rows.length === 0 ? (
        <StateBlock
            kind="empty"
            title={t(`partner_desk.empty.${props.tab}`)}
            message=""
        />
    ) : (
        <ul
            aria-label={t('partner_desk.title')}
            aria-busy={list.busy || undefined}
            className="flex flex-col gap-4"
        >
            {list.rows.map((row) => (
                <li key={row.id}>
                    <AdminCard title={t(`partner_desk.kind.${row.kind}`)}>
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge
                                tone={
                                    row.status === 'requested'
                                        ? 'warning'
                                        : 'neutral'
                                }
                            >
                                {t(`partner_desk.status.${row.status}`)}
                            </Badge>
                        </div>
                        <div className="flex flex-col gap-1 text-body text-text-primary">
                            <p>
                                {t(
                                    row.kind === 'medicine'
                                        ? 'partner_desk.medicines'
                                        : 'partner_desk.tests',
                                    { count: row.tests },
                                )}
                            </p>
                            {row.visitFrom === null ? null : (
                                <p>
                                    {t('partner_desk.visit')}:{' '}
                                    {format.dateTime(row.visitFrom)}
                                </p>
                            )}
                            {row.answerBy === null ? null : (
                                <p>
                                    {t('partner_desk.answer_by', {
                                        time: format.dateTime(row.answerBy),
                                    })}
                                </p>
                            )}
                            {row.sentAt === null ? null : (
                                <p className="text-text-secondary">
                                    {t('partner_desk.sent_at')}:{' '}
                                    {format.dateTime(row.sentAt)}
                                </p>
                            )}
                        </div>
                        <Button
                            asChild
                            className="self-start max-sm:self-stretch"
                        >
                            <Link href={row.url}>
                                {t('partner_desk.open', { number: row.number })}
                            </Link>
                        </Button>
                    </AdminCard>
                </li>
            ))}
        </ul>
    );

    return (
        <AdminPage
            title={t('partner_desk.title')}
            description={props.partner}
            activeKey="partner-orders"
        >
            {props.isPaused ? (
                <Alert tone="info" title={t('partner_desk.paused')} />
            ) : null}
            <Tabs
                label={t('partner_desk.title')}
                value={props.tab}
                onChange={open}
                tabs={TABS.map((tab) => ({
                    value: tab,
                    label:
                        tab === 'new' && props.waiting > 0
                            ? `${t('partner_desk.tab.new')} (${format.number(props.waiting)})`
                            : t(`partner_desk.tab.${tab}`),
                    content: tab === props.tab ? rows : null,
                }))}
            />
            {list.footer}
        </AdminPage>
    );
}
