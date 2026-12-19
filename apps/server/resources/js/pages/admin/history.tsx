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

/** "role.permissions_changed" -> "role permissions changed" until the lead names the actions. */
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
                    actionLabel={plainAction}
                />
            </AdminCard>
        </AdminPage>
    );
}
