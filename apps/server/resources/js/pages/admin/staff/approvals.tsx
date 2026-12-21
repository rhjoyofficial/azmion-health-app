// The changes to admin accounts that wait for a second admin (WP-09 security review 19 Dec,
// departure FIX-1). ADM only. Not drawn in Figma: built from the AD-08 kit patterns. Each row
// names the change, the account, who asked and until when, with the buttons this admin may use.
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { StaffApprovalList } from '@/kit/admin/staff-approvals';
import { useI18n } from '@/kit/i18n/i18n';
import type { StaffApprovalsPageProps } from '@/types/admin-pages';

export default function StaffApprovals({ approvals }: StaffApprovalsPageProps) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();

    return (
        <AdminPage
            title={t('admin_staff.approval.list_title')}
            description={t('admin_staff.approval.list_description')}
            dialog={dialog}
        >
            <AdminCard>
                <StaffApprovalList rows={approvals.data} run={run} />
            </AdminCard>
        </AdminPage>
    );
}
