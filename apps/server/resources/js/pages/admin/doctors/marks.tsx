// The marks of a doctor's state, the same in the list and on the page (AD-12): hidden, bookable or
// not, and in the list what still waits. The status itself is its own badge.
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { DoctorRow, DoctorStatus } from '@/types/doctors-pages';

export const STATUS_TONE: Record<DoctorStatus, BadgeTone> = {
    draft: 'neutral',
    applied: 'info',
    under_review: 'info',
    changes_requested: 'warning',
    approved: 'success',
    rejected: 'danger',
    suspended: 'danger',
    left: 'neutral',
};

/** Sent and not decided: a reviewer still comes, or is there. */
export function isWaiting(status: DoctorStatus): boolean {
    return status === 'applied' || status === 'under_review';
}

/** Approved once: only then do the marks and the registration say anything (R9, H2). */
export function wasApproved(status: DoctorStatus): boolean {
    return ['approved', 'suspended', 'left'].includes(status);
}

export function DoctorMarks({
    doctor,
}: {
    doctor: Pick<DoctorRow, 'isHidden' | 'isBookable'> &
        Partial<Pick<DoctorRow, 'hasRenewalWaiting' | 'isDocumentMissing'>>;
}) {
    const { t } = useI18n();

    return (
        <span className="flex flex-wrap gap-2">
            <Badge tone={doctor.isBookable ? 'info' : 'neutral'}>
                {doctor.isBookable
                    ? t('doctors_common.mark.bookable')
                    : t('doctors_common.mark.not_bookable')}
            </Badge>
            {doctor.isHidden ? (
                <Badge tone="warning">{t('doctors_common.mark.hidden')}</Badge>
            ) : null}
            {doctor.hasRenewalWaiting ? (
                <Badge tone="warning">
                    {t('doctors_common.mark.renewal_waiting')}
                </Badge>
            ) : null}
            {doctor.isDocumentMissing ? (
                <Badge tone="warning">
                    {t('doctors_common.mark.document_missing')}
                </Badge>
            ) : null}
        </span>
    );
}
