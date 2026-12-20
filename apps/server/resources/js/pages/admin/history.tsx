// The record history page (plan-WP-09 decision 48): one route per record type (roles, staff, rule
// data, areas, CMS entries), each behind the record's own read right; the trail comes from
// AuditTrailReader::forModel() in cursor mode, newest first. Settings and brand keep their own
// history pages (decisions 11 and 56). There is no generic "trail of any subject" page.
import { History } from 'lucide-react';
import { AuditTrail } from '@/kit/data/audit-trail';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { RecordHistoryPageProps } from '@/types/admin-pages';

/** "booking.created" -> "booking created": the words of an action the list has no words for. */
function plainAction(action: string): string {
    return action.replace(/[._]+/g, ' ').trim();
}

export default function RecordHistory({
    subject,
    history,
    actions,
}: RecordHistoryPageProps) {
    const { t } = useI18n();
    const title = t('admin_common.history_of', { name: subject.label });
    // F-4 (plan-WP-09 step 4): every action written on these five records has words in both
    // languages (RecordHistoryTest checks the server's list); anything else shows its plain code.
    const actionLabel = (action: string): string => {
        const key = `admin_common.action.${action}`;
        const words = t(key);

        return words === key ? plainAction(action) : words;
    };

    return (
        <AdminPage
            title={title}
            description={t('admin_common.history.description')}
            back={{ href: actions.back, label: t('admin_common.back') }}
        >
            <AdminCard
                title={subject.label}
                actions={
                    <Badge tone="neutral" icon={History}>
                        {t(`admin_common.history.subject.${subject.type}`)}
                    </Badge>
                }
            >
                <AuditTrail
                    prop="history"
                    data={history}
                    title={t('admin_common.history')}
                    actionLabel={actionLabel}
                />
            </AdminCard>
        </AdminPage>
    );
}
