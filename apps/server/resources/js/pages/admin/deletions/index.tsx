// What the nightly deletion took and what the next night will take (plan-WP-25, AD-58). Ids, kinds and rules only: nothing here says
// whose row it was. There is no button "delete now"; the only one lets a run go on that the brake stopped, with a reason and the PIN.
import { useState } from 'react';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { RuleLine } from './parts/rule-line';
import type { DeletionRow, DeletionRule, DeletionsPage } from './types';

export default function Deletions({
    rules,
    rows,
    kinds,
    ruleKeys,
    nextNight,
    reasonMin,
}: DeletionsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [releasing, setReleasing] = useState<DeletionRule | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);

    const release = (reason?: string) => {
        const url = releasing?.last?.releaseUrl ?? null;

        if (url === null || busy) {
            return;
        }

        setBusy(true);
        setFailure(null);
        run(
            { method: 'post', url, data: { reason: reason ?? '' } },
            {
                onSuccess: () => setReleasing(null),
                onDeferred: () => setReleasing(null),
                onError: (failed) => {
                    setReleasing(null);
                    setFailure(
                        String(
                            Object.values(failed)[0] ??
                                t('admin_deletions.release.not_done'),
                        ),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const columns: Column<DeletionRow>[] = [
        {
            key: 'kind',
            header: t('admin_deletions.column.kind'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 flex-col">
                    <span className="break-words">{row.kind}</span>
                    <span
                        dir="ltr"
                        className="text-small break-all text-text-secondary"
                    >
                        {row.recordId}
                    </span>
                </span>
            ),
        },
        {
            key: 'when',
            header: t('admin_deletions.column.when'),
            priority: 2,
            cell: (row) => format.dateTime(row.at),
        },
        {
            key: 'method',
            header: t('admin_deletions.column.method'),
            priority: 3,
            cell: (row) => t(`admin_deletions.method.${row.method}`),
        },
        {
            key: 'rule',
            header: t('admin_deletions.column.rule'),
            priority: 4,
            ownLine: true,
            cell: (row) => (
                <span className="break-all">
                    {row.rule}: {row.ruleValue}
                </span>
            ),
        },
        {
            key: 'files',
            header: t('admin_deletions.column.files'),
            align: 'end',
            priority: 5,
            cell: (row) => format.number(row.files),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'kind',
            label: t('admin_deletions.column.kind'),
            options: kinds.map((kind) => ({ value: kind, label: kind })),
        },
        {
            kind: 'select',
            name: 'rule',
            label: t('admin_deletions.column.rule'),
            options: ruleKeys.map((rule) => ({ value: rule, label: rule })),
        },
        { kind: 'date', name: 'day', label: t('admin_deletions.filter.day') },
    ];

    return (
        <AdminPage
            title={t('admin_deletions.title')}
            description={t('admin_deletions.description')}
            activeKey="deletions"
            dialog={dialog}
        >
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            <AdminCard
                title={t('admin_deletions.rules.title', {
                    when: format.dateTime(nextNight),
                })}
            >
                <ul className="flex flex-col gap-4">
                    {rules.map((rule) => (
                        <RuleLine
                            key={rule.rule}
                            rule={rule}
                            onRelease={() => setReleasing(rule)}
                        />
                    ))}
                </ul>
            </AdminCard>
            <h2 className="text-h2 text-text-primary">
                {t('admin_deletions.log.title')}
            </h2>
            <DataTable
                prop="rows"
                data={rows}
                columns={columns}
                filters={filters}
                caption={t('admin_deletions.log.title')}
                captionHidden
                getRowId={(row) => row.id}
                empty={{
                    title: t('admin_deletions.log.empty.title'),
                    message: t('admin_deletions.log.empty.message'),
                }}
            />
            <ConfirmDialog
                open={releasing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setReleasing(null);
                    }
                }}
                tone="danger"
                title={t('admin_deletions.release.title')}
                description={
                    releasing?.last
                        ? t('admin_deletions.release.body', {
                              rule: t(`admin_deletions.rule.${releasing.rule}`),
                              count: format.number(releasing.last.due),
                          })
                        : ''
                }
                confirmLabel={t('admin_deletions.release.confirm')}
                reasonRequired={{
                    minLength: reasonMin,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                    hint: t('admin_common.reason.hint_no_name'),
                }}
                busy={busy}
                onConfirm={release}
            />
        </AdminPage>
    );
}
