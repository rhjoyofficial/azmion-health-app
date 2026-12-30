// The quality reviews that were given to this medical lead (FR-ADM-06, plan-WP-16 decision 38).
import { Link } from '@inertiajs/react';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type {
    QualityReviewRow,
    QualityReviewsPage,
} from '@/types/recording-pages';

export default function QualityReviews({
    reviews,
    hasLeads,
    withoutLead,
}: QualityReviewsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<QualityReviewRow>[] = [
        {
            key: 'day',
            header: t('recording_office.reviews.day'),
            priority: 1,
            cell: (row) => (
                <Link
                    href={row.url}
                    className="text-text-link underline"
                    aria-label={t('recording_office.reviews.open_of', {
                        doctor: row.doctor,
                        day: format.date(row.day),
                    })}
                >
                    {format.date(row.day)}
                </Link>
            ),
        },
        {
            key: 'doctor',
            header: t('recording_office.reviews.doctor'),
            priority: 1,
            cell: (row) => row.doctor,
        },
        {
            key: 'points',
            header: t('recording_office.reviews.points'),
            priority: 2,
            cell: (row) => (
                <Badge tone={row.status === 'done' ? 'neutral' : 'warning'}>
                    {row.points === null
                        ? t('recording_office.reviews.waits')
                        : t('recording_office.reviews.of_100', {
                              points: row.points,
                          })}
                </Badge>
            ),
        },
    ];

    return (
        <AdminPage
            title={t('recording_office.reviews.title')}
            description={t('recording_office.reviews.description')}
        >
            {hasLeads ? null : (
                <Alert
                    tone="warning"
                    title={t('recording_office.reviews.no_lead')}
                />
            )}
            {withoutLead === 0 ? null : (
                <Alert
                    tone="warning"
                    title={t('recording_office.reviews.without_lead', {
                        count: withoutLead,
                    })}
                />
            )}
            <DataTable
                prop="reviews"
                data={reviews}
                columns={columns}
                caption={t('recording_office.reviews.title')}
                captionHidden
                getRowId={(row) => row.reviewId}
                empty={{
                    title: t('recording_office.reviews.none'),
                    message: t('recording_office.reviews.none_message'),
                }}
            />
        </AdminPage>
    );
}
