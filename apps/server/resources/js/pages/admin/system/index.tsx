// Our services and the backups (AD-59, FR-FND-07, plan-WP-26 part 26g): what is red and since when, who was told, what is over. The only
// button says "I have seen it", and the messages stop. Nothing can be started, stopped or restored from here.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { StateLine } from './parts/state-line';
import { ToldList } from './parts/told-list';
import type { AlarmRow, ServiceLine, SystemPage } from './types';

/** What to do, for a service whose name alone does not say it. The line is the one of infra/server/runbooks/release.md, step 7. */
const commands: Partial<Record<string, string>> = {
    table_parts: 'dc run --rm owner php artisan core:partitions --months=24',
};

export default function System({
    services,
    backups,
    isWatching,
    watchedAt,
    repeatMinutes,
    open,
    rows,
}: SystemPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [isBusy, setBusy] = useState(false);
    const name = (alarm: AlarmRow) =>
        t(`admin_system.service.${alarm.service}`);

    const todo = ({ service, state }: ServiceLine) => {
        const command = commands[service];

        return command === undefined || state === 'well' || state === 'unknown'
            ? undefined
            : t(`admin_system.todo.${service}`, { command });
    };

    const see = (url: string) => {
        if (isBusy) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data: {} },
            { onFinish: () => setBusy(false) },
        );
    };

    const columns: Column<AlarmRow>[] = [
        {
            key: 'service',
            header: t('admin_system.column.service'),
            priority: 1,
            cell: name,
        },
        {
            key: 'from',
            header: t('admin_system.column.from'),
            priority: 2,
            cell: (row) => format.dateTime(row.startedAt),
        },
        {
            key: 'to',
            header: t('admin_system.column.to'),
            priority: 3,
            cell: (row) => (row.endedAt ? format.dateTime(row.endedAt) : ''),
        },
        {
            key: 'told',
            header: t('admin_system.column.told'),
            priority: 4,
            ownLine: true,
            cell: (row) => (
                <span className="flex min-w-0 flex-col gap-1">
                    <ToldList told={row.told} />
                    <SeenLine alarm={row} />
                </span>
            ),
        },
    ];

    return (
        <AdminPage
            title={t('admin_system.title')}
            description={t('admin_system.description')}
            activeKey="system"
            dialog={dialog}
        >
            {isWatching ? null : (
                <Alert tone="danger" title={t('admin_system.asleep.title')}>
                    {t('admin_system.asleep.body', {
                        when: watchedAt
                            ? format.dateTime(watchedAt)
                            : t('admin_system.asleep.never'),
                    })}
                </Alert>
            )}
            <AdminCard
                title={t('admin_system.open.title')}
                description={
                    open.length === 0
                        ? t('admin_system.open.none')
                        : t('admin_system.open.repeat', {
                              minutes: format.number(repeatMinutes),
                          })
                }
            >
                {open.length === 0 ? null : (
                    <ul className="flex flex-col gap-6">
                        {open.map((alarm) => (
                            <li
                                key={alarm.id}
                                className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                            >
                                <div className="flex min-w-0 flex-col gap-1">
                                    <span className="text-label break-words text-text-primary">
                                        {name(alarm)}
                                    </span>
                                    <span className="text-small text-text-secondary">
                                        {t('admin_system.since', {
                                            when: format.dateTime(
                                                alarm.startedAt,
                                            ),
                                        })}
                                    </span>
                                    <span className="text-small text-text-primary">
                                        {t('admin_system.told.title')}
                                    </span>
                                    <ToldList told={alarm.told} />
                                    <SeenLine alarm={alarm} />
                                </div>
                                {alarm.seenUrl === null ? null : (
                                    <Button
                                        variant="secondary"
                                        disabled={isBusy}
                                        onClick={() => see(alarm.seenUrl ?? '')}
                                        aria-label={t('admin_system.seen.of', {
                                            name: name(alarm),
                                        })}
                                    >
                                        {t('admin_system.seen.button')}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </AdminCard>
            <AdminCard
                title={t('admin_system.services.title')}
                description={
                    watchedAt
                        ? t('admin_system.looked', {
                              when: format.dateTime(watchedAt),
                          })
                        : undefined
                }
            >
                <ul className="flex flex-col gap-4">
                    {services.map((one) => (
                        <StateLine
                            key={one.service}
                            {...one}
                            more={todo(one)}
                        />
                    ))}
                </ul>
            </AdminCard>
            {backups === null ? null : (
                <AdminCard title={t('admin_system.backups.title')}>
                    <ul className="flex flex-col gap-4">
                        {backups.map((one) => (
                            <StateLine
                                key={one.part}
                                service={one.part}
                                state={one.state}
                                since={one.since}
                                more={
                                    one.lastGoodAt
                                        ? t('admin_system.backups.last', {
                                              when: format.dateTime(
                                                  one.lastGoodAt,
                                              ),
                                          })
                                        : t('admin_system.backups.none')
                                }
                            />
                        ))}
                    </ul>
                </AdminCard>
            )}
            <h2 className="text-h2 text-text-primary">
                {t('admin_system.history.title')}
            </h2>
            <DataTable
                prop="rows"
                data={rows}
                columns={columns}
                caption={t('admin_system.history.title')}
                captionHidden
                getRowId={(row) => row.id}
                empty={{
                    title: t('admin_system.history.empty.title'),
                    message: t('admin_system.history.empty.message'),
                }}
            />
        </AdminPage>
    );
}

function SeenLine({ alarm }: { alarm: AlarmRow }) {
    const { t } = useI18n();
    const format = useFormat();

    return alarm.seenAt === null ? null : (
        <span className="text-small break-words text-text-secondary">
            {t('admin_system.seen.by', {
                who: alarm.seenBy ?? t('admin_system.told.gone'),
                when: format.dateTime(alarm.seenAt),
            })}
        </span>
    );
}
