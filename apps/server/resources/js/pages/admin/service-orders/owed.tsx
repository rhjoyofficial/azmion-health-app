// What we owe the partners for paid orders (plan-WP-22 decision 22). Only a list with its sum: nothing is paid out from here.
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { OfficeOwedPage, OwedRow } from '@/types/service-pages';
import { Fact, Facts } from './parts/facts';

export default function Owed(props: OfficeOwedPage) {
    const { t } = useI18n();
    const format = useFormat();
    // Finance may not open the page of a partner.
    const isLinked = props.partners.data.every((row) => row.url !== null);

    const columns: Column<OwedRow>[] = [
        {
            key: 'name',
            header: t('office_orders.owed.name'),
            priority: 1,
            cell: (row) => row.name,
        },
        {
            key: 'ready',
            header: t('office_orders.owed.ready'),
            align: 'end',
            cell: (row) => format.money(row.readyTaka),
        },
        {
            key: 'waiting',
            header: t('office_orders.owed.waiting'),
            align: 'end',
            cell: (row) => format.money(row.waitingTaka),
        },
    ];

    return (
        <AdminPage
            title={t('office_orders.owed')}
            description={t('office_orders.owed_text')}
            activeKey="service-orders"
            back={{ href: props.listUrl, label: t('office_orders.back') }}
        >
            <AdminCard title={t('office_orders.owed.all')}>
                <Facts>
                    <Fact label={t('office_orders.owed.ready')}>
                        {format.money(props.readyTaka)}
                    </Fact>
                    <Fact label={t('office_orders.owed.waiting')}>
                        {format.money(props.waitingTaka)}
                    </Fact>
                </Facts>
            </AdminCard>
            <DataTable
                prop="partners"
                data={props.partners}
                columns={columns}
                caption={t('office_orders.owed')}
                captionHidden
                getRowId={(row) => row.id}
                rowHref={isLinked ? (row) => row.url ?? '' : undefined}
                empty={{ title: t('office_orders.owed.empty') }}
            />
        </AdminPage>
    );
}
