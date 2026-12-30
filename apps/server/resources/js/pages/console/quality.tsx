// What was said about the doctor's own calls, without the name of whoever said it (plan-WP-16 decision 38).
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnQualityPage } from '@/types/recording-pages';

type Row = OwnQualityPage['reviews']['data'][number];

export default function OwnQuality({ reviews }: OwnQualityPage) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<Row>[] = [
        {
            key: 'call',
            header: t('recording.list.call'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col gap-1">
                    {row.startedAt === null
                        ? null
                        : format.dateTime(row.startedAt)}
                    <strong className="text-body-strong">
                        {t('recording.quality.of_100', {
                            points: row.points ?? 0,
                        })}
                    </strong>
                </span>
            ),
        },
        {
            key: 'remark',
            header: t('recording.quality.remark'),
            priority: 1,
            cell: (row) => (
                <div className="flex flex-col gap-2">
                    <dl className="flex flex-col gap-1">
                        {Object.entries(row.answers ?? {}).map(
                            ([question, answer]) => (
                                <div
                                    key={question}
                                    className="flex justify-between gap-4"
                                >
                                    <dt className="min-w-0 text-text-secondary">
                                        {question}
                                    </dt>
                                    <dd>
                                        {t(`recording.quality.is.${answer}`)}
                                    </dd>
                                </div>
                            ),
                        )}
                    </dl>
                    {row.remark === null ? null : (
                        <p className="whitespace-pre-wrap">{row.remark}</p>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AuthWorkArea
            surface="console"
            title={t('recording.quality.title')}
            activeKey="schedule"
        >
            <div className="mx-auto flex w-full max-w-5xl min-w-0 flex-col gap-6">
                <h1 className="text-h1 text-text-primary">
                    {t('recording.quality.title')}
                </h1>
                <DataTable
                    prop="reviews"
                    data={reviews}
                    columns={columns}
                    caption={t('recording.quality.title')}
                    captionHidden
                    getRowId={(row) => row.reviewId}
                    empty={{
                        title: t('recording.quality.none'),
                        message: t('recording.quality.none_message'),
                    }}
                />
            </div>
        </AuthWorkArea>
    );
}
