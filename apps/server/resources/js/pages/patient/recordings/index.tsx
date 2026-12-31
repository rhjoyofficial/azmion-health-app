// The recordings of a person, the newest first (plan-WP-16, routes).
import { Link } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { RecordingListPage } from '@/types/recording-pages';

type Row = RecordingListPage['recordings']['data'][number];

export default function Recordings({ recordings }: RecordingListPage) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<Row>[] = [
        {
            key: 'call',
            header: t('recording.list.call'),
            priority: 1,
            cell: (row) => {
                const date =
                    row.startedAt === null
                        ? ''
                        : format.dateTime(row.startedAt);

                return (
                    <Link
                        href={row.url}
                        className="text-text-link underline"
                        aria-label={t('recording.list.open_of', {
                            doctor: row.doctor,
                            date,
                        })}
                    >
                        {row.doctor}, {date}
                    </Link>
                );
            },
        },
        {
            key: 'until',
            header: t('recording.list.until'),
            priority: 1,
            cell: (row) =>
                row.watchUntil === null
                    ? t('recording.list.is_over')
                    : format.dateTime(row.watchUntil),
        },
    ];

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('recording.list.title')}
            activeKey="bookings"
            actingFor={null}
        >
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <h1 className="text-h1 text-text-primary">
                    {t('recording.list.title')}
                </h1>
                <DataTable
                    prop="recordings"
                    data={recordings}
                    columns={columns}
                    caption={t('recording.list.title')}
                    captionHidden
                    getRowId={(row) => row.consultId}
                    empty={{
                        title: t('recording.list.none'),
                        message: t('recording.list.none_message'),
                    }}
                />
            </div>
        </AuthWorkArea>
    );
}
