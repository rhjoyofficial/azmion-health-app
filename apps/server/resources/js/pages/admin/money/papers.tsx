// Finance: every receipt, invoice and credit note, the newest first (plan-WP-13 decision 36). The address of a file is signed and lives
// for a short time; a file that is not made yet has none, and the row says that it is coming.
import { useMemo } from 'react';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { FinancePaperRow, FinancePapersPage } from '@/types/payment-pages';

export default function FinancePapers({ papers }: FinancePapersPage) {
    const { t } = useI18n();
    const format = useFormat();
    // The table tells a new page of rows by the object it is given.
    const rows = useMemo(() => ({ ...papers, links: {} }), [papers]);

    const columns: Column<FinancePaperRow>[] = [
        {
            key: 'number',
            header: t('papers.number'),
            priority: 1,
            cell: (row) => <span className="font-mono">{row.number}</span>,
        },
        {
            key: 'kind',
            header: t('papers.page.kind'),
            priority: 2,
            cell: (row) => t(`papers.kind.${row.kind}`),
        },
        {
            key: 'date',
            header: t('papers.date'),
            priority: 3,
            cell: (row) => format.dateTime(row.issuedAt),
        },
        {
            key: 'total',
            header: t('papers.total'),
            align: 'end',
            priority: 4,
            cell: (row) => format.money(row.totalTaka),
        },
        {
            key: 'file',
            header: t('papers.page.file'),
            priority: 5,
            cell: (row) =>
                row.url === null ? (
                    <span className="text-small text-text-secondary">
                        {t('papers.page.making')}
                    </span>
                ) : (
                    // A file, not a page of ours: a plain link, and the browser saves it.
                    <a
                        href={row.url}
                        aria-label={t('papers.page.open_label', {
                            number: row.number,
                        })}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t('papers.page.open')}
                    </a>
                ),
        },
    ];

    return (
        <AdminPage
            title={t('papers.page.title')}
            description={t('papers.page.intro')}
        >
            <DataTable
                prop="papers"
                data={rows}
                columns={columns}
                caption={t('papers.page.title')}
                captionHidden
                getRowId={(row) => row.number}
                rowLabel={(row) => row.number}
                empty={
                    <StateBlock
                        kind="empty"
                        title={t('papers.page.empty')}
                        message={t('papers.page.empty_text')}
                    />
                }
            />
        </AdminPage>
    );
}
