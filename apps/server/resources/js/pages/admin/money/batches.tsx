// The batches that go to the bank, newest first (plan-WP-13 decision 40).
import { Link } from '@inertiajs/react';
import { Landmark } from 'lucide-react';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { BatchRow, BatchesPage } from '@/types/payout-pages';
import { MoneyTabs, cardClass } from './parts';
import { BatchBadge } from './payout-parts';

const ALLOWED = { filters: [], sorts: [] } as const;

export default function Batches({ batches }: BatchesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const list = useCursorList<BatchRow>(
        'batches',
        { ...batches, links: {} },
        ALLOWED,
    );

    return (
        <AdminPage
            title={t('money_office.batches.title')}
            description={t('money_office.batches.description')}
            activeKey="money"
        >
            <MoneyTabs current="batches" />
            {list.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={Landmark}
                    title={t('money_office.batches.none')}
                    message={t('money_office.batches.none_hint')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {list.rows.map((row) => {
                        const day = format.date(
                            `${row.scheduledFor}T00:00:00+06:00`,
                        );
                        const total = format.money(row.totalTaka);

                        return (
                            <li key={row.id}>
                                <article className={cardClass}>
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <h2 className="text-h3 text-text-primary">
                                            {total}
                                        </h2>
                                        <BatchBadge status={row.status} />
                                    </div>
                                    <p className="text-body text-text-secondary">
                                        {t('money_office.batches.line', {
                                            day,
                                            count: format.number(
                                                row.itemsCount,
                                            ),
                                        })}
                                    </p>
                                    <Link
                                        href={row.url}
                                        aria-label={t(
                                            'money_office.batches.open_of',
                                            { day, total },
                                        )}
                                        className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                                    >
                                        {t('money_office.batches.open')}
                                    </Link>
                                </article>
                            </li>
                        );
                    })}
                </ul>
            )}
            {list.hasMore ? (
                <LoadMore
                    onClick={list.loadMore}
                    loading={list.loadingMore}
                    failed={list.moreFailed}
                />
            ) : null}
        </AdminPage>
    );
}
