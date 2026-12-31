// What doctors told us about consults they gave (DA-50, plan-WP-15 decision 37): to read, for operations and the medical lead.
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { DoctorNoteRow, DoctorNotesPage } from '@/types/review-pages';

export default function DoctorNotes({ list }: DoctorNotesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<DoctorNoteRow>[] = [
        {
            key: 'words',
            header: t('reviews_desk.notes.column'),
            priority: 1,
            ownLine: true,
            cell: (row) => (
                <span className="max-w-prose break-words whitespace-pre-line">
                    {row.words ?? t('reviews_desk.no_words')}
                </span>
            ),
        },
        {
            key: 'doctor',
            header: t('reviews_desk.column.doctor'),
            priority: 2,
            cell: (row) => row.doctor ?? t('reviews_desk.no_doctor'),
        },
        {
            key: 'given',
            header: t('reviews_desk.column.given'),
            priority: 3,
            cell: (row) => format.dateTime(row.givenAt),
        },
    ];

    return (
        <AdminPage
            title={t('reviews_desk.notes.title')}
            description={t('reviews_desk.notes.description')}
            activeKey="consult-notes"
        >
            <AdminCard>
                <DataTable
                    prop="list"
                    data={list}
                    columns={columns}
                    caption={t('reviews_desk.notes.title')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('reviews_desk.empty.title'),
                        message: t('reviews_desk.notes.empty'),
                    }}
                />
            </AdminCard>
        </AdminPage>
    );
}
