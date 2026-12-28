// SkipLink, ActingForBar and SampleDataRibbon (spec/06 section 0 global components, AD-03).
import { Link, usePage } from '@inertiajs/react';
import {
    FlaskConical,
    HandHeart,
    ShieldCheck,
    UserRoundCheck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useFocusOnHeading } from '@/lib/heading-focus';
import { cn } from '@/lib/utils';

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

export type ActingForKind = 'caregiver' | 'guardian' | 'health_worker';

const actingIcons: Record<ActingForKind, LucideIcon> = {
    caregiver: HandHeart,
    guardian: ShieldCheck,
    health_worker: UserRoundCheck,
};

/**
 * Shown on every page while someone acts for another person (caregiver, guardian, health worker
 * in an assist session), so nobody forgets whose record they are changing. Fixed ink text on a
 * light tint in both themes, like the banners (design index section 10).
 */
export function ActingForBar({
    kind,
    name,
    onEnd,
    endHref,
    className,
}: {
    kind: ActingForKind;
    name: string;
    onEnd?: () => void;
    /** A link instead of a handler (for example the end-session route). */
    endHref?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const action = t(
        kind === 'health_worker'
            ? 'nav.acting_for.end_session'
            : 'nav.acting_for.switch_back',
    );
    const actionClass =
        'inline-flex min-h-touch shrink-0 items-center rounded-sm px-3 text-label text-text-primary underline underline-offset-4 hover:bg-surface-info-hover';

    return (
        <div
            data-acting-for={kind}
            className={cn(
                'flex flex-wrap items-center gap-x-3 gap-y-1 bg-surface-info-subtle px-6 py-1.5 text-body text-text-primary max-md:px-4',
                className,
            )}
        >
            <Icon icon={actingIcons[kind]} className="text-text-info" />
            <p className="min-w-0 flex-1">
                {t(`nav.acting_for.${kind}`, { name })}
            </p>
            {endHref ? (
                <Link href={endHref} className={actionClass}>
                    {action}
                </Link>
            ) : onEnd ? (
                <button type="button" onClick={onEnd} className={actionClass}>
                    {action}
                </button>
            ) : null}
        </div>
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
