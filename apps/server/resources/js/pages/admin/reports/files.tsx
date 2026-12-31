// The files of reports somebody ordered (AD-55, plan-WP-24 decision 11). While one is being made the list asks again by itself.
import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { ReportFileRow, ReportFilesPage } from '@/types/report-pages';
import { useCells } from './cells';

const ASK_AGAIN_MS = 5000;

const tones: Record<ReportFileRow['state'], BadgeTone> = {
    queued: 'neutral',
    running: 'info',
    ready: 'success',
    failed: 'danger',
    expired: 'neutral',
};

export default function ReportFiles({ files }: ReportFilesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { date } = useCells();
    const isWaiting = files.data.some(
        ({ state }) => state === 'queued' || state === 'running',
    );

    useEffect(() => {
        if (!isWaiting) {
            return;
        }

        const timer = setInterval(
            () => router.reload({ only: ['files'] }),
            ASK_AGAIN_MS,
        );

        return () => clearInterval(timer);
    }, [isWaiting]);

    const days = (row: ReportFileRow) =>
        t('reports.files.days_value', {
            from: date(row.from),
            to: date(row.to),
        });

    const columns: Column<ReportFileRow>[] = [
        {
            key: 'report',
            header: t('reports.files.report'),
            priority: 1,
            cell: (row) => t(`reports.${row.report}.name`),
        },
        {
            key: 'days',
            header: t('reports.files.days'),
            priority: 2,
            cell: days,
        },
        {
            key: 'format',
            header: t('reports.files.format'),
            priority: 4,
            cell: (row) => t(`reports.files.${row.format}`),
        },
        {
            key: 'ordered',
            header: t('reports.files.ordered_at'),
            priority: 5,
            cell: (row) => format.dateTime(row.orderedAt),
        },
        {
            key: 'state',
            header: t('reports.files.state'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    <Badge tone={tones[row.state]}>
                        {t(`reports.files.state.${row.state}`)}
                    </Badge>
                    {row.failedReason ? (
                        <span className="text-small text-text-secondary">
                            {t(`reports.failed.${row.failedReason}`)}
                        </span>
                    ) : null}
                    {row.expiresAt !== null && row.rows !== null ? (
                        <span className="text-small text-text-secondary">
                            {t('reports.files.until', {
                                count: format.number(row.rows),
                                time: format.dateTime(row.expiresAt),
                            })}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'file',
            header: t('reports.files.file'),
            priority: 6,
            cell: (row) =>
                row.url === null ? null : (
                    // A file, not a page of ours: a plain link, and the browser saves it.
                    <a
                        href={row.url}
                        aria-label={t('reports.files.open_label', {
                            report: t(`reports.${row.report}.name`),
                            days: days(row),
                        })}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t('reports.files.open')}
                    </a>
                ),
        },
    ];

    return (
        <AdminPage
            title={t('reports.files.title')}
            description={t('reports.files.about')}
        >
            <DataTable
                prop="files"
                data={files}
                columns={columns}
                caption={t('reports.files.title')}
                captionHidden
                getRowId={(row) => row.id}
                rowLabel={(row) => t(`reports.${row.report}.name`)}
                empty={{
                    title: t('reports.files.empty.title'),
                    message: t('reports.files.empty.message'),
                }}
            />
        </AdminPage>
    );
}
