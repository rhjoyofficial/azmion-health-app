// Our questions to the doctor of this login (plan-WP-15 decision 29). Nothing here says that somebody complained.
import { Head, Link } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { QuestionRow, QuestionsPage } from '@/types/complaint-pages';

export default function Questions({ list, questionsUrl }: QuestionsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<QuestionRow>[] = [
        {
            key: 'asked',
            header: t('questions.column.asked'),
            priority: 1,
            cell: (row) => (
                <Link
                    href={`${questionsUrl}/${row.id}`}
                    className="inline-flex min-h-touch items-center text-body-strong text-text-link underline-offset-4 hover:underline"
                >
                    {format.dateTime(row.askedAt)}
                </Link>
            ),
        },
        {
            key: 'until',
            header: t('questions.column.until'),
            priority: 2,
            cell: (row) => format.date(row.answerBy),
        },
        {
            key: 'state',
            header: t('questions.column.state'),
            priority: 3,
            cell: (row) =>
                row.answeredAt !== null ? (
                    <Badge tone="success">{t('questions.answered')}</Badge>
                ) : (
                    <Badge tone={row.isLate ? 'danger' : 'warning'}>
                        {t(row.isLate ? 'questions.late' : 'questions.open')}
                    </Badge>
                ),
        },
    ];

    return (
        <AuthWorkArea
            surface="console"
            title={t('questions.title')}
            activeKey="questions"
        >
            <Head title={t('questions.title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4">
                <p className="text-body text-text-secondary">
                    {t('questions.description')}
                </p>
                <AdminCard>
                    <DataTable
                        prop="list"
                        data={list}
                        columns={columns}
                        caption={t('questions.list')}
                        captionHidden
                        getRowId={(row) => row.id}
                        empty={{
                            title: t('questions.empty.title'),
                            message: t('questions.empty.message'),
                        }}
                    />
                </AdminCard>
            </div>
        </AuthWorkArea>
    );
}
