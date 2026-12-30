// SkipLink and SampleDataRibbon (spec/06 section 0 global components, AD-03).
import { usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useFocusOnHeading } from '@/lib/heading-focus';

/**
 * The first stop of the Tab order: jumps over the menus to <main id="main">. Every frame begins with it, so it also says where the
 * focus of a new page is.
 */
export function SkipLink() {
    const { t } = useI18n();
    useFocusOnHeading();

    return (
        <a
            href="#main"
            className="sr-only z-50 rounded-sm bg-surface-card px-4 py-3 text-label text-text-link shadow-raised focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
        >
            {t('nav.skip_to_main')}
        </a>
    );
}

/** "SAMPLE DATA" across the top of the admin panel while sample mode is on (AD-03). */
export function SampleDataRibbon({ show }: { show?: boolean }) {
    const { t } = useI18n();
    const { props } = usePage();
    // Typed read: if the server type lost `sampleMode`, this line fails tsc (plan-WP-06 R2).
    const shared: boolean = props.sampleMode;
    const on = show ?? shared === true;

    if (!on) {
        return null;
    }

    return (
        <section aria-label={t('nav.sample_ribbon')}>
            <p
                data-sample-ribbon=""
                className="flex items-center justify-center gap-2 border-b border-dashed border-border-warning bg-surface-warning-subtle py-1 text-overline text-text-warning"
            >
                <Icon icon={FlaskConical} size="sm" />
                {t('nav.sample_ribbon')}
            </p>
        </section>
    );
}
