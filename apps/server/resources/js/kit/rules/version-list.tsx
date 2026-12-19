// The versions of one rule kind (plan-WP-09 decision 12; Figma AD-25 version table): version and
// title, status, author, publisher, published date and the "Sample rules" badge. Each row opens
// its version. Server-driven (ListQuery page mode): the browser never sorts or pages.
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { Badge } from '@/kit/display/badge';
import { StatusBadge } from '@/kit/display/status-badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { RuleSetVersionRow } from '@/types/admin-pages';
import { statusMap } from './rule-words';

export function VersionList({
    data,
    prop = 'versions',
}: {
    data: Paginated<RuleSetVersionRow> | undefined;
    prop?: string;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const statuses = statusMap(t);

    const columns: Column<RuleSetVersionRow>[] = [
        {
            key: 'version',
            header: t('admin_rules.versions.column.version'),
            sortKey: 'version_no',
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-0.5">
                    <span className="text-body-strong">
                        {t('admin_common.version', { n: row.versionNo })}
                    </span>
                    <span className="text-small text-text-secondary">
                        {row.title}
                    </span>
                </span>
            ),
        },
        {
            key: 'status',
            header: t('admin_rules.versions.column.status'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    <StatusBadge status={row.status} map={statuses} />
                    {row.sampleMode ? (
                        <Badge tone="sample">
                            {t('admin_rules.sample.badge')}
                        </Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'author',
            header: t('admin_rules.versions.column.author'),
            priority: 3,
            cell: (row) => row.author,
        },
        {
            key: 'publisher',
            header: t('admin_rules.versions.column.publisher'),
            cell: (row) => row.publisher ?? t('admin_common.none'),
        },
        {
            key: 'published_at',
            header: t('admin_rules.versions.column.published_at'),
            sortKey: 'published_at',
            cell: (row) =>
                row.publishedAt
                    ? format.date(row.publishedAt)
                    : t('admin_common.none'),
        },
    ];

    return (
        <DataTable
            prop={prop}
            data={data}
            columns={columns}
            caption={t('admin_rules.versions.caption')}
            captionHidden
            getRowId={(row) => row.id}
            rowHref={(row) => row.showUrl}
            empty={{
                title: t('admin_rules.versions.empty.title'),
                message: t('admin_rules.versions.empty.message'),
            }}
        />
    );
}
