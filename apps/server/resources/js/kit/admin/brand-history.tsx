// The brand version history of AD-38 (plan-WP-09 decision 56): one row per brand key change, with
// who, when (Dhaka), the key, the old and the new value (a logo as its picture), the reason and
// the brand version the row made. Page mode, newest first, as the server sends it.
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { BrandHistoryRow, SettingValue } from '@/types/admin-pages';

const KNOWN_KEYS = [
    'brand.name_en',
    'brand.name_bn',
    'brand.logo_file',
    'brand.colour_tokens',
    'brand.support_phone',
];

function plain(value: SettingValue): string | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    if (typeof value === 'object') {
        return Object.entries(value as Record<string, unknown>)
            .map(([key, item]) => `${key}: ${String(item)}`)
            .join(', ');
    }

    return String(value);
}

function ValueCell({
    value,
    logoUrl,
    alt,
}: {
    value: SettingValue;
    logoUrl: string | null;
    alt: string;
}) {
    const { t } = useI18n();

    if (logoUrl) {
        return (
            <img
                src={logoUrl}
                alt={alt}
                className="size-10 rounded-sm object-contain"
            />
        );
    }

    return (
        <span className="text-body break-words text-text-primary">
            {plain(value) ?? t('admin_brand.history.empty_value')}
        </span>
    );
}

export function BrandHistory({
    history,
}: {
    history: Paginated<BrandHistoryRow> | undefined;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const keyLabel = (key: string) =>
        KNOWN_KEYS.includes(key)
            ? t(`admin_brand.key.${key.slice('brand.'.length)}`)
            : key;

    const columns: Column<BrandHistoryRow>[] = [
        {
            key: 'changedAt',
            header: t('admin_brand.history.when'),
            cell: (row) => (
                <span className="flex flex-col">
                    <span>{format.date(row.changedAt)}</span>
                    <span className="text-small text-text-secondary">
                        {format.time(row.changedAt)}
                    </span>
                </span>
            ),
            priority: 1,
        },
        {
            key: 'key',
            header: t('admin_brand.history.key'),
            cell: (row) => keyLabel(row.key),
            priority: 2,
        },
        {
            key: 'old',
            header: t('admin_brand.history.old'),
            cell: (row) => (
                <ValueCell
                    value={row.oldValue}
                    logoUrl={row.oldLogoUrl}
                    alt={t('admin_brand.history.old_logo')}
                />
            ),
            priority: 4,
        },
        {
            key: 'new',
            header: t('admin_brand.history.new'),
            cell: (row) => (
                <ValueCell
                    value={row.newValue}
                    logoUrl={row.newLogoUrl}
                    alt={t('admin_brand.history.new_logo')}
                />
            ),
            priority: 3,
        },
        {
            key: 'reason',
            header: t('admin_brand.history.reason'),
            cell: (row) => row.reason,
            priority: 5,
        },
        {
            key: 'changedBy',
            header: t('admin_brand.history.by'),
            cell: (row) => row.changedBy,
            priority: 6,
        },
        {
            key: 'brandVersion',
            header: t('admin_brand.history.version'),
            cell: (row) =>
                t('admin_brand.version', {
                    n: format.number(row.brandVersion),
                }),
            priority: 7,
        },
    ];

    return (
        <DataTable
            prop="history"
            data={history}
            columns={columns}
            caption={t('admin_brand.history.title')}
            captionHidden
            getRowId={(row) => row.id}
            empty={{
                title: t('admin_brand.history.none_title'),
                message: t('admin_brand.history.none'),
            }}
        />
    );
}
