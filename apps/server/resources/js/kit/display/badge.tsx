// Badge 6:90: 11 tones, always with words (colour is never the only signal). The AI chip is
// violet and only for AI; the perk chip is gold and only for perks (design index rules).
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export type BadgeTone =
    | 'neutral'
    | 'primary'
    | 'success'
    | 'warning'
    | 'danger'
    | 'info'
    | 'ai'
    | 'perk'
    | 'sample'
    | 'assisted'
    | 'follow-up';

const tones: Record<BadgeTone, string> = {
    neutral: 'bg-surface-sunken text-text-secondary',
    primary: 'bg-surface-primary-subtle text-text-link',
    success: 'bg-surface-success-subtle text-text-success',
    warning: 'bg-surface-warning-subtle text-text-warning',
    danger: 'bg-surface-danger-subtle text-text-danger',
    info: 'bg-surface-info-subtle text-text-info',
    // Figma has no Night text token for AI: ai/100 keeps 10.9:1 on the Night surface.
    ai: 'bg-surface-ai-subtle text-ai-700 dark:text-ai-100',
    perk: 'bg-perk-50 text-perk-700',
    sample: 'border border-dashed border-border-warning bg-surface-warning-subtle text-text-warning',
    assisted: 'bg-surface-info-subtle text-text-info',
    'follow-up': 'bg-surface-primary-subtle text-text-link',
};

export function Badge({
    tone = 'neutral',
    icon,
    className,
    children,
}: {
    tone?: BadgeTone;
    icon?: LucideIcon;
    className?: string;
    children: ReactNode;
}) {
    return (
        <span
            data-tone={tone}
            className={cn(
                'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-caption',
                tones[tone],
                className,
            )}
        >
            {icon ? <Icon icon={icon} size="sm" /> : null}
            {children}
        </span>
    );
}
