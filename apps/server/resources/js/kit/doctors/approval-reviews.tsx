// The decisions about an application, newest first (plan-WP-11 decision 20): who, when, what was ticked with the words of
// that day, and why. Only for a reader who decides applications: the server sends none to anybody else.
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ApprovalReview } from '@/types/doctors-pages';

const TONE: Record<ApprovalReview['decision'], BadgeTone> = {
    approve: 'success',
    reject: 'danger',
    request_changes: 'warning',
};

export function ApprovalReviews({ reviews }: { reviews: ApprovalReview[] }) {
    const { t } = useI18n();
    const format = useFormat();

    if (reviews.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('doctors_admin.reviews.none')}
            </p>
        );
    }

    return (
        <ol className="flex flex-col gap-4">
            {reviews.map((review, index) => (
                <li
                    key={`${review.decidedAt}-${index}`}
                    className="flex flex-col gap-2 border-b border-border-default pb-4 last:border-b-0 last:pb-0"
                >
                    <span className="flex flex-wrap items-center gap-2">
                        <Badge tone={TONE[review.decision]}>
                            {t(
                                `doctors_admin.reviews.decision.${review.decision}`,
                            )}
                        </Badge>
                        <span className="text-small text-text-secondary">
                            {t('doctors_admin.reviews.by', {
                                name: review.reviewerName,
                                when: format.dateTime(review.decidedAt),
                            })}
                        </span>
                    </span>
                    {review.reason ? (
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {review.reason}
                        </p>
                    ) : null}
                    {review.checklist.length === 0 ? null : (
                        <ul className="flex flex-col gap-1">
                            {review.checklist.map((item) => (
                                <li
                                    key={item.text}
                                    className="text-small break-words text-text-secondary"
                                >
                                    {item.isTicked
                                        ? t('doctors_admin.reviews.ticked')
                                        : t('doctors_admin.reviews.not_ticked')}
                                    {': '}
                                    {item.text}
                                </li>
                            ))}
                        </ul>
                    )}
                </li>
            ))}
        </ol>
    );
}
