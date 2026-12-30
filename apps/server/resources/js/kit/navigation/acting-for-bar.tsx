// ActingForBar (spec/06 section 0 global components). A file of its own: the pages of the website load bars.tsx.
import { Link } from '@inertiajs/react';
import { HandHeart, ShieldCheck, UserRoundCheck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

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
