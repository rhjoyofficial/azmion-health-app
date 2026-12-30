// The reports that wait for the answer of this doctor, the soonest end first (plan-WP-17 decision 39). A row names the patient and the
// hours; what was sent stands only on the page of the report.
import { Head, Link } from '@inertiajs/react';
import { useId } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RxReportDeskPage,
    RxWaitingReport,
} from '@/types/prescriptions-report';

const ALLOWED = { filters: [], sorts: [] };

export default function WaitingReports({ reports }: RxReportDeskPage) {
    const { t } = useI18n();
    const list = useCursorList<RxWaitingReport>('reports', reports, ALLOWED);
    const title = t('rx_report.desk.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="reports">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('rx_report.desk.empty')}
                        message={t('rx_report.desk.empty_hint')}
                    />
                ) : (
                    <ul aria-label={title} className="flex flex-col gap-4">
                        {list.rows.map((row) => (
                            <Row key={row.id} row={row} />
                        ))}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore}
                        failed={list.moreFailed}
                    />
                ) : null}
            </div>
        </AuthWorkArea>
    );
}

function Row({ row }: { row: RxWaitingReport }) {
    const { t } = useI18n();
    const format = useFormat();
    const aboutId = useId();

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border-default bg-surface-card p-4">
            <div id={aboutId} className="flex min-w-0 flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="text-body-strong wrap-anywhere text-text-primary">
                        {row.name}
                    </p>
                    {row.isLate ? (
                        <Badge tone="danger">{t('rx_report.desk.late')}</Badge>
                    ) : null}
                </div>
                <p className="text-body text-text-secondary">
                    {t('rx_report.desk.due', {
                        date: format.dateTime(row.dueAt),
                    })}
                </p>
            </div>
            <Button asChild variant="secondary">
                <Link href={row.url} aria-describedby={aboutId}>
                    {t('rx_report.desk.open')}
                </Link>
            </Button>
        </li>
    );
}
