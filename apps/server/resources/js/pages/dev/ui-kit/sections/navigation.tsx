// Gallery section of group NAVIGATION (plan-WP-06 "Parallel groups"). Owned by that group: replace
// the body with every component of the group in every state.
import { useI18n } from '@/kit/i18n/i18n';

export default function NavigationSection() {
    const { t } = useI18n();

    return (
        <p className="text-body text-text-muted">{t('dev.sections.pending')}</p>
    );
}
