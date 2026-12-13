// StatusBadge: a status code becomes a Badge tone plus words (colour is never the only signal).
// The kit knows the common codes; a module passes its own map for the rest. An unknown code shows
// as it is in a neutral badge, so nothing disappears silently.
import { Check, CircleDashed, Clock, Pencil, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';

export type StatusStyle = { tone: BadgeTone; label: string; icon?: LucideIcon };

const known: Record<
    string,
    { tone: BadgeTone; key: string; icon?: LucideIcon }
> = {
    active: { tone: 'success', key: 'data.status.active', icon: Check },
    completed: { tone: 'success', key: 'data.status.completed', icon: Check },
    paid: { tone: 'success', key: 'data.status.paid', icon: Check },
    pending: { tone: 'warning', key: 'data.status.pending', icon: Clock },
    upcoming: { tone: 'info', key: 'data.status.upcoming', icon: Clock },
    draft: { tone: 'neutral', key: 'data.status.draft', icon: Pencil },
    refunded: { tone: 'info', key: 'data.status.refunded' },
    suspended: {
        tone: 'warning',
        key: 'data.status.suspended',
        icon: CircleDashed,
    },
    cancelled: { tone: 'danger', key: 'data.status.cancelled', icon: X },
    failed: { tone: 'danger', key: 'data.status.failed', icon: X },
};

export function StatusBadge({
    status,
    map,
    className,
}: {
    status: string;
    /** Module statuses: code => tone and already translated words. Wins over the kit's list. */
    map?: Record<string, StatusStyle>;
    className?: string;
}) {
    const { t } = useI18n();
    const own = map?.[status];
    const kit = known[status];
    const style: StatusStyle =
        own ??
        (kit
            ? { tone: kit.tone, label: t(kit.key), icon: kit.icon }
            : { tone: 'neutral', label: status });

    return (
        <Badge tone={style.tone} icon={style.icon} className={className}>
            {style.label}
        </Badge>
    );
}
