// AD-12, tab "history" (plan-WP-11). Owner: group B. How the status moved, the decisions, and what was written down. The
// server leaves out what the reader's own keys do not cover (R9); the page shows what it was sent.
import { AuditTrail } from '@/kit/data/audit-trail';
import { ApprovalReviews } from '@/kit/doctors/approval-reviews';
import { StatusSteps } from '@/kit/doctors/status-steps';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { DoctorTabProps } from './registry';

const ACTIONS = [
    'doctor.registered',
    'doctor.application_submitted',
    'doctor.status_changed',
    'doctor.hidden',
    'doctor.application_decided',
    'doctor.application_retention_changed',
    'doctor.profile_updated',
    'doctor.profile_change_decided',
    'doctor.bmdc_corrected',
    'doctor.phone_changed',
    'doctor.second_step_reset',
    'doctor.login_unlocked',
    'doctor.looked_up',
    'doctor.duty_roles_changed',
];
const FIELDS = [
    'status',
    'is_hidden',
    'decision',
    'is_accepted',
    'bmdc_number',
    'full_name',
    'title',
    'sex',
    'languages',
    'degrees',
    'specialities',
    'bio_bn',
    'bio_en',
    'photo_file_id',
    'reapply_allowed_from',
    'erase_after',
    'duty_roles',
    'is_duty_doctor',
    'is_supervisor',
    'old_phone_masked',
    'new_phone_masked',
    'paired_audit_id',
];

export default function HistoryTab({ data }: DoctorTabProps<'history'>) {
    const { t } = useI18n();
    // The code itself stands where an action or a field has no words.
    const words =
        (prefix: 'action' | 'field', known: readonly string[]) =>
        (code: string) =>
            known.includes(code) ? t(`doctors_admin.${prefix}.${code}`) : code;

    return (
        <div className="flex flex-col gap-6">
            <AdminCard title={t('doctors_admin.history.statuses')}>
                {data.statuses.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('doctors_admin.history.statuses.none')}
                    </p>
                ) : (
                    <StatusSteps steps={data.statuses} />
                )}
            </AdminCard>
            {data.reviews === null ? null : (
                <AdminCard title={t('doctors_admin.reviews.title')}>
                    <ApprovalReviews reviews={data.reviews} />
                </AdminCard>
            )}
            {/* "Load more" asks for the whole prop again with the next cursor: a page keeps one level of a prop. */}
            <AuditTrail
                prop="history"
                data={data.audit}
                title={t('doctors_admin.history.audit')}
                actionLabel={words('action', ACTIONS)}
                fieldLabel={words('field', FIELDS)}
            />
        </div>
    );
}
