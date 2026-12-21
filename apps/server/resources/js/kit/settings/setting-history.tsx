// SettingHistory (plan-WP-09 decision 11; FL-33 step 5): the changes of one setting, newest first
// as the server sends them, paginated. Each row: when (Dhaka), who, the scope, the action (set,
// clear, cancel), old and new value, the reason and the time it takes effect. A cancelled change
// stays in the list, marked "Cancelled" with who and when. "Use this value again" only where the
// server gives the link (a user who may edit the key); the save then goes through the normal
// confirm, reason and step-up. Whoever may open the history sees the values (decision 7).
import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { Badge } from '@/kit/display/badge';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { useFormat } from '@/kit/i18n/hooks';
import type { SettingHistoryRow, SettingType } from '@/types/admin-pages';
import { ValueView } from './value-view';

export function SettingHistory({
    data,
    type,
    settingKey,
    prop = 'history',
}: {
    data: Paginated<SettingHistoryRow> | undefined;
    type: SettingType;
    settingKey: string;
    prop?: string;
}) {
    const { t } = useI18n();
    const format = useFormat();

    const columns: Column<SettingHistoryRow>[] = [
        {
            key: 'when',
            header: t('admin_settings.history.when'),
            priority: 1,
            cell: (row) => format.dateTime(row.changedAt),
        },
        {
            key: 'who',
            header: t('admin_settings.history.who'),
            priority: 3,
            cell: (row) => row.changedBy,
        },
        {
            key: 'scope',
            header: t('admin_settings.history.scope'),
            cell: (row) =>
                row.scopeLabel
                    ? `${t(`admin_settings.scope.${row.scope}`)}: ${row.scopeLabel}`
                    : t('admin_settings.scope.global'),
        },
        {
            key: 'action',
            header: t('admin_settings.history.action'),
            priority: 2,
            cell: (row) => (
                <div className="flex flex-col items-start gap-1">
                    <span>
                        {t(`admin_settings.history.action.${row.action}`)}
                    </span>
                    {row.cancelled ? (
                        <>
                            <Badge tone="danger">
                                {t('admin_common.cancelled')}
                            </Badge>
                            <span className="text-small text-text-secondary">
                                {t('admin_settings.history.cancelled_by', {
                                    who: row.cancelled.by,
                                    when: format.dateTime(row.cancelled.at),
                                })}
                            </span>
                        </>
                    ) : null}
                </div>
            ),
        },
        {
            key: 'values',
            header: t('admin_settings.history.old_new'),
            priority: 4,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    <ValueView
                        type={type}
                        value={row.oldValue}
                        settingKey={settingKey}
                    />
                    <Icon icon={ArrowRight} size="sm" />
                    <ValueView
                        type={type}
                        value={row.newValue}
                        settingKey={settingKey}
                    />
                </span>
            ),
        },
        {
            key: 'reason',
            header: t('admin_settings.history.reason'),
            cell: (row) => <span className="break-words">{row.reason}</span>,
        },
        {
            key: 'effective',
            header: t('admin_settings.history.effective'),
            cell: (row) => format.dateTime(row.effectiveFrom),
        },
        {
            key: 'again',
            header: t('admin_settings.column.open'),
            align: 'end',
            cell: (row) =>
                row.useAgainUrl ? (
                    <Link
                        href={row.useAgainUrl}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t('admin_settings.use_again')}
                    </Link>
                ) : null,
        },
    ];

    return (
        <DataTable
            prop={prop}
            data={data}
            columns={columns}
            caption={t('admin_settings.history.caption')}
            captionHidden
            getRowId={(row) => row.id}
            empty={{ title: t('admin_common.history.empty') }}
        />
    );
}
