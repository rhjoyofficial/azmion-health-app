// Icons 42:14: Lucide at 24 px (size/icon) or 16 px (size/icon-sm), stroke 1.75 (decision 7).
// Decorative by default (hidden from screen readers); pass `label` when the icon alone means something.
import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

export type IconTone = 'default' | 'primary' | 'current';

const tones: Record<IconTone, string> = {
    default: 'text-icon-default',
    primary: 'text-icon-primary',
    current: '',
};

export function Icon({
    icon: Glyph,
    size = 'md',
    tone = 'current',
    label,
    className,
}: {
    icon: LucideIcon;
    size?: 'md' | 'sm';
    tone?: IconTone;
    label?: string;
    className?: string;
}) {
    return (
        <Glyph
            strokeWidth={1.75}
            className={cn(
                'shrink-0',
                size === 'md'
                    ? 'size-[var(--size-icon)]'
                    : 'size-[var(--size-icon-sm)]',
                tones[tone],
                className,
            )}
            aria-hidden={label ? undefined : true}
            aria-label={label}
            role={label ? 'img' : undefined}
            focusable="false"
        />
    );
}
