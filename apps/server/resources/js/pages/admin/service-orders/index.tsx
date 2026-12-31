// AD-49: every order at a partner, for the office. No patient is named here. Finance gets the same list without what was ordered.
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import type { FilterDef } from '@/kit/data/filter-bar';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { OfficeOrderRow, OfficeOrdersPage } from '@/types/service-pages';
import { ORDER_TONE } from './parts/tones';

const KINDS = ['lab_home_collection', 'lab_walk_in', 'medicine'] as const;
const CALL_URL = '/admin/service-orders?filter[state]=call';
const LATE_URL = '/admin/service-orders?filter[state]=late';

export default function ServiceOrders(props: OfficeOrdersPage) {
    const { t } = useI18n();
    const format = useFormat();

    const columns: Column<OfficeOrderRow>[] = [
        {
            key: 'number',
            header: t('office_orders.number'),
            priority: 1,
            cell: (row) => row.number,
        },
        {
            key: 'partner',
            header: t('office_orders.partner'),
            cell: (row) => row.partner,
        },
        {
            key: 'kind',
            header: t('office_orders.kind'),
            cell: (row) =>
                row.kind === null ? '' : t(`office_orders.kind.${row.kind}`),
        },
        {
            key: 'ordered_at',
            header: t('office_orders.ordered_at'),
            cell: (row) => format.dateTime(row.orderedAt),
        },
        {
            key: 'total',
            header: t('office_orders.total'),
            align: 'end',
            cell: (row) =>
                row.totalTaka === null
                    ? t('office_orders.no_price')
                    : format.money(row.totalTaka),
        },
        {
            key: 'status',
            header: t('office_orders.status'),
            cell: (row) => (
                <span className="flex flex-wrap gap-2">
                    <Badge tone={ORDER_TONE[row.status]}>
                        {t(`office_orders.status.${row.status}`)}
                    </Badge>
                    {row.isLate ? (
                        <Badge tone="danger">{t('office_orders.late')}</Badge>
                    ) : null}
                    {row.isCallDue ? (
                        <Badge tone="danger">{t('office_orders.call')}</Badge>
                    ) : null}
                    {row.isPaid ? null : (
                        <Badge tone="neutral">
                            {t('office_orders.unpaid')}
                        </Badge>
                    )}
                </span>
            ),
        },
    ];
    const kinds: FilterDef[] = [
        {
            kind: 'select',
            name: 'kind',
            label: t('office_orders.kind'),
            options: KINDS.map((kind) => ({
                value: kind,
                label: t(`office_orders.kind.${kind}`),
            })),
        },
    ];

    return (
        <AdminPage
            title={t('office_orders.title')}
            description={t('office_orders.description')}
            activeKey="service-orders"
            actions={
                <Button asChild variant="secondary">
                    <Link href={props.owedUrl}>{t('office_orders.owed')}</Link>
                </Button>
            }
        >
            {props.toCall === 0 ? null : (
                <Alert
                    tone="danger"
                    title={t('office_orders.call_title', {
                        count: props.toCall,
                    })}
                >
                    <p>{t('office_orders.call_text')}</p>
                    <Link
                        href={CALL_URL}
                        className="inline-flex min-h-touch items-center underline"
                    >
                        {t('office_orders.late_show')}
                    </Link>
                </Alert>
            )}
            {props.late === 0 ? null : (
                <Alert
                    tone="warning"
                    title={t('office_orders.late_title', { count: props.late })}
                >
                    <p>{t('office_orders.late_text')}</p>
                    <Link
                        href={LATE_URL}
                        className="inline-flex min-h-touch items-center underline"
                    >
                        {t('office_orders.late_show')}
                    </Link>
                </Alert>
            )}
            <DataTable
                prop="orders"
                data={props.orders}
                columns={
                    props.seesOrders
                        ? columns
                        : columns.filter((column) => column.key !== 'kind')
                }
                caption={t('office_orders.title')}
                captionHidden
                getRowId={(row) => row.id}
                rowHref={(row) => row.url}
                filters={[
                    {
                        kind: 'search',
                        name: 'number',
                        label: t('office_orders.number_search'),
                    },
                    {
                        kind: 'search',
                        name: 'partner',
                        label: t('office_orders.partner_search'),
                    },
                    {
                        kind: 'select',
                        name: 'state',
                        label: t('office_orders.state'),
                        options: (
                            ['late', 'call', 'open', 'over'] as const
                        ).map((state) => ({
                            value: state,
                            label: t(`office_orders.state.${state}`),
                        })),
                    },
                    ...(props.seesOrders ? kinds : []),
                    {
                        kind: 'date',
                        name: 'day',
                        label: t('office_orders.day'),
                    },
                ]}
                empty={{ title: t('office_orders.empty') }}
            />
        </AdminPage>
    );
}
