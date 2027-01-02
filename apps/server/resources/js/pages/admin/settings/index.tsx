// AD-32 settings catalogue (plan-WP-09 decisions 7, 9, 10; Figma 73:24320 for the look). The
// groups on the left, the list on the right: search, group and scope filter (the server's
// filter[group], filter[q], filter[scope]), and each row the policy lets this user see: label,
// key, value by type (none for a user who may only open the history), overrides counted, the next
// scheduled change, and the link. Brand rows are read-only here and link to the Brand page
// (decision 10). The server filters every row; the page hides nothing itself.
import { Link } from '@inertiajs/react';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { useListVisit } from '@/kit/data/use-list';
import { useI18n } from '@/kit/i18n/i18n';
import { useFormat } from '@/kit/i18n/hooks';
import { AdminPage } from '@/kit/layouts/admin-page';
import { ValueView } from '@/kit/settings/value-view';
import { cn } from '@/lib/utils';
import type {
    ScopeType,
    SettingListRow,
    SettingsIndexPageProps,
} from '@/types/admin-pages';

const FILTERS = ['q', 'group', 'scope'] as const;
const SCOPES: ScopeType[] = ['role', 'area', 'speciality', 'doctor', 'partner'];

function RowLink({ row }: { row: SettingListRow }) {
    const { t, locale } = useI18n();
    const label = row.label[locale];
    const word =
        row.stepUpClass === 'brand' && row.canSeeValue
            ? t('admin_settings.brand_link')
            : row.canEdit
              ? t('admin_common.change')
              : row.canSeeValue
                ? t('admin_common.open')
                : t('admin_common.history');

    return (
        <Link
            href={row.showUrl}
            className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
        >
            {word}
            <span className="sr-only"> {label}</span>
        </Link>
    );
}

export default function SettingsIndex({
    settings,
    groups,
    filters,
}: SettingsIndexPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const list = useListVisit(
        'settings',
        { filters: FILTERS, sorts: [] },
        settings,
    );
    const activeGroup = filters.group ?? list.state.filters.group ?? null;

    const columns: Column<SettingListRow>[] = [
        {
            key: 'setting',
            header: t('admin_settings.column.setting'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 flex-col gap-0.5">
                    <span className="text-body-strong text-text-primary">
                        {row.label[locale]}
                    </span>
                    <span className="font-mono text-small break-all text-text-secondary">
                        {row.key}
                    </span>
                </span>
            ),
        },
        {
            key: 'value',
            header: t('admin_settings.column.value'),
            priority: 2,
            cell: (row) =>
                row.canSeeValue ? (
                    <ValueView
                        type={row.type}
                        value={row.value}
                        settingKey={row.key}
                    />
                ) : (
                    <span className="text-small text-text-secondary">
                        {t('admin_settings.value.hidden')}
                    </span>
                ),
        },
        {
            key: 'overrides',
            header: t('admin_settings.column.overrides'),
            cell: (row) =>
                row.overrideCount > 0
                    ? t('admin_settings.overrides', {
                          count: row.overrideCount,
                      })
                    : t('admin_common.none'),
        },
        {
            key: 'next',
            header: t('admin_settings.column.next'),
            cell: (row) =>
                row.nextScheduledAt ? format.dateTime(row.nextScheduledAt) : '',
        },
        {
            key: 'open',
            header: t('admin_settings.column.open'),
            align: 'end',
            priority: 3,
            cell: (row) => <RowLink row={row} />,
        },
    ];

    const filterDefs: FilterDef[] = [
        {
            kind: 'search',
            name: 'q',
            label: t('admin_settings.filter.search'),
        },
        {
            kind: 'select',
            name: 'group',
            label: t('admin_settings.filter.group'),
            options: groups.map((group) => ({
                value: group.key,
                label: group.label[locale],
            })),
        },
        {
            kind: 'select',
            name: 'scope',
            label: t('admin_settings.filter.scope'),
            options: SCOPES.map((scope) => ({
                value: scope,
                label: t(`admin_settings.scope.${scope}`),
            })),
        },
    ];

    const groupButton = (key: string | null, label: string) => {
        const current = (activeGroup ?? null) === key;

        return (
            <li key={key ?? 'all'}>
                <button
                    type="button"
                    aria-current={current ? 'true' : undefined}
                    onClick={() => list.visit({ filters: { group: key } })}
                    className={cn(
                        'flex min-h-touch w-full items-center rounded-md px-3 text-left text-body text-text-primary hover:bg-surface-primary-subtle',
                        current &&
                            'bg-surface-primary-subtle text-body-strong text-text-link',
                    )}
                >
                    {label}
                </button>
            </li>
        );
    };

    return (
        <AdminPage
            title={t('admin_settings.title')}
            description={t('admin_settings.description')}
        >
            <div className="grid gap-6 lg:grid-cols-[220px_minmax(0,1fr)]">
                <nav
                    aria-label={t('admin_settings.groups')}
                    className="max-lg:hidden"
                >
                    <ul className="flex flex-col gap-1">
                        {groupButton(null, t('admin_settings.all_groups'))}
                        {groups.map((group) =>
                            groupButton(group.key, group.label[locale]),
                        )}
                    </ul>
                </nav>
                <section className="min-w-0 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                    <DataTable
                        prop="settings"
                        data={settings}
                        columns={columns}
                        caption={t('admin_settings.table.caption')}
                        captionHidden
                        getRowId={(row) => row.key}
                        filters={filterDefs}
                        empty={{
                            title: t('admin_settings.empty.title'),
                            message: t('admin_settings.empty.message'),
                        }}
                    />
                </section>
            </div>
        </AdminPage>
    );
}
