// The queue of open support number moves (plan-WP-08 decision 37, linked from AD-09): requests
// from the lost-SIM page that wait for the check (pending) or for the second person's approval
// (verified), oldest first. Phones are masked; the two match results show as words, never the
// typed name or birth date (they are not kept). A row that needs more care is marked: the holder of a
// number the account left asks, another number asks too, or an earlier request was stopped or refused.
// The server pages the list.
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { PhoneMoveRow, PhoneMovesPageProps } from '@/types/admin-pages';

export default function PhoneMoves({ moves }: PhoneMovesPageProps) {
    const { t } = useI18n();
    const format = useFormat();

    const match = (matched: boolean, yes: string, no: string) => (
        <Badge tone={matched ? 'success' : 'warning'}>
            {matched ? yes : no}
        </Badge>
    );

    /** What makes a request need more care than the others; nothing for a plain one. */
    const marksOf = (row: PhoneMoveRow): string[] =>
        [
            row.returns && t('accounts.admin.moves.mark.returns'),
            row.otherClaims > 0 &&
                t('accounts.admin.moves.mark.claims', { n: row.otherClaims }),
            row.earlier.objected > 0 &&
                t('accounts.admin.moves.mark.objected', {
                    n: row.earlier.objected,
                }),
            row.earlier.refused > 0 &&
                t('accounts.admin.moves.mark.refused', {
                    n: row.earlier.refused,
                }),
        ].filter((words) => words !== false);

    const columns: Column<PhoneMoveRow>[] = [
        {
            key: 'account',
            header: t('accounts.admin.moves.column.account'),
            priority: 1,
            cell: (row) => row.accountName,
        },
        {
            key: 'old',
            header: t('accounts.admin.moves.column.old'),
            priority: 3,
            cell: (row) => (
                <span className="text-mono">{row.oldPhoneMasked}</span>
            ),
        },
        {
            key: 'new',
            header: t('accounts.admin.moves.column.new'),
            cell: (row) => (
                <span className="text-mono">{row.newPhoneMasked}</span>
            ),
        },
        {
            key: 'checks',
            header: t('accounts.admin.moves.column.checks'),
            cell: (row) => (
                <span className="flex flex-wrap gap-2">
                    {match(
                        row.nameMatched,
                        t('accounts.admin.moves.name_matched'),
                        t('accounts.admin.moves.name_not_matched'),
                    )}
                    {match(
                        row.birthDateMatched,
                        t('accounts.admin.moves.birth_matched'),
                        t('accounts.admin.moves.birth_not_matched'),
                    )}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('accounts.admin.moves.column.status'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-wrap gap-2">
                    <Badge
                        tone={row.status === 'verified' ? 'info' : 'warning'}
                    >
                        {t(`accounts.admin.moves.status.${row.status}`)}
                    </Badge>
                    {marksOf(row).map((words) => (
                        <Badge key={words} tone="danger">
                            {words}
                        </Badge>
                    ))}
                </span>
            ),
        },
        {
            key: 'asked',
            header: t('accounts.admin.moves.column.asked'),
            cell: (row) => format.dateTime(row.createdAt),
        },
    ];

    return (
        <AdminPage
            title={t('accounts.admin.moves.title')}
            description={t('accounts.admin.moves.description')}
        >
            <DataTable
                prop="moves"
                data={moves}
                columns={columns}
                caption={t('accounts.admin.moves.caption')}
                captionHidden
                getRowId={(row) => row.requestId}
                rowHref={(row) => row.url}
                empty={{
                    title: t('accounts.admin.moves.empty.title'),
                    message: t('accounts.admin.moves.empty.message'),
                }}
            />
        </AdminPage>
    );
}
