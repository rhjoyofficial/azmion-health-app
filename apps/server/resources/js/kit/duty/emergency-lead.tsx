// The way from a patient of the shift to the question of an emergency access (plan-WP-19 decision 22). The server gives the address, or none.
import { useI18n } from '@/kit/i18n/i18n';

export function EmergencyLead({
    url,
    name,
}: {
    url: string | null;
    /** On a page with more than one patient. */
    name?: string;
}) {
    const { t } = useI18n();

    if (url === null) {
        return null;
    }

    const words = t('work_emergency.lead');

    // A load of its own, never a visit: the rules of the page of a call about camera and line stay behind with it.
    return (
        <a
            href={url}
            aria-label={name === undefined ? undefined : `${words}: ${name}`}
            className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
        >
            {words}
        </a>
    );
}
