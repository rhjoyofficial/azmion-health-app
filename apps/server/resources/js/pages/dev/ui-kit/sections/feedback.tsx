// Gallery section of group FEEDBACK (plan-WP-06 "Parallel groups"). Owned by that group: replace
// the body with every component of the group in every state.
import { useI18n } from '@/kit/i18n/i18n';

export default function FeedbackSection() {
    const { t } = useI18n();

    return (
        <p className="text-body text-text-muted">{t('dev.sections.pending')}</p>
    );
}
