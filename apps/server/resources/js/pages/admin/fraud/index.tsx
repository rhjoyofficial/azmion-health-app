// The list of misuse (plan-WP-25, AD-24): what our rules found, for a person to look at. Counts only; names stand on the page of a line.
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { FraudPage, FraudRow } from './types';

const STATUSES = ['open', 'dismissed', 'confirmed'] as const;

export default function Fraud({ rows, signals }: FraudPage) {
    const { t } = useI18n();
    const format = useFormat();

    const columns: Column<FraudRow>[] = [
        {
            key: 'signal',
            header: t('admin_fraud.column.signal'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 flex-col">
                    <span>{t(`admin_fraud.signal.${row.signal}`)}</span>
                    {row.kind ? (
                        <span className="text-small text-text-secondary">
                            {t(`admin_fraud.kind.${row.kind}`)}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'amount',
            header: t('admin_fraud.column.amount'),
            align: 'end',
            priority: 2,
            cell: (row) => format.number(row.amount),
        },
        {
            key: 'times',
            header: t('admin_fraud.column.times'),
            priority: 4,
            cell: (row) =>
                t('admin_fraud.times', { count: format.number(row.times) }),
        },
        {
            key: 'last',
            header: t('admin_fraud.column.last'),
            priority: 3,
            cell: (row) => format.dateTime(row.lastAt),
        },
        {
            key: 'status',
            header: t('admin_fraud.column.status'),
            priority: 5,
            cell: (row) => t(`admin_fraud.status.${row.status}`),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'status',
            label: t('admin_fraud.column.status'),
            options: STATUSES.map((status) => ({
                value: status,
                label: t(`admin_fraud.status.${status}`),
            })),
        },
        {
            kind: 'select',
            name: 'signal',
            label: t('admin_fraud.column.signal'),
            options: signals.map((signal) => ({
                value: signal,
                label: t(`admin_fraud.signal.${signal}`),
            })),
        },
    ];

    return (
        <AdminPage
            title={t('admin_fraud.title')}
            description={t('admin_fraud.description')}
            activeKey="fraud"
        >
            <Alert tone="info" title={t('admin_fraud.only_app')} />
            <DataTable
                prop="rows"
                data={rows}
                columns={columns}
                filters={filters}
                caption={t('admin_fraud.title')}
                captionHidden
                getRowId={(row) => row.id}
                rowHref={(row) => row.url}
                empty={{
                    title: t('admin_fraud.empty.title'),
                    message: t('admin_fraud.empty.message'),
                }}
            />
        </AdminPage>
    );
}
