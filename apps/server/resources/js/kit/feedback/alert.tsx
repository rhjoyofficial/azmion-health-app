// Alert 6:335: an inline message box. Tones Danger (with a red border), Warning, Info, AI,
// Success. Always icon plus words, never colour alone; a hidden tone word ("Error:") goes first
// for screen readers. Light tint in both themes like the Banner, so the words use fixed
// primitives. `announce` makes it a live message (danger an alert, the rest a status) for an
// alert that appears after an action; a static alert stays plain content.
import { Check, Info, Sparkles, TriangleAlert } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export type AlertTone = 'danger' | 'warning' | 'info' | 'ai' | 'success';

const tones: Record<
    AlertTone,
    { icon: LucideIcon; surface: string; title: string }
> = {
    danger: {
        icon: TriangleAlert,
        surface: 'border-[1.5px] border-danger-600 bg-danger-50',
        title: 'text-danger-600',
    },
    warning: {
        icon: TriangleAlert,
        surface: 'bg-warning-50',
        title: 'text-warning-700',
    },
    info: { icon: Info, surface: 'bg-info-50', title: 'text-info-600' },
    ai: { icon: Sparkles, surface: 'bg-ai-50', title: 'text-ai-700' },
    success: {
        icon: Check,
        surface: 'bg-success-50',
        title: 'text-success-600',
    },
};

export type AlertProps = {
    tone: AlertTone;
    title: string;
    children?: ReactNode;
    announce?: boolean;
    className?: string;
};

export function Alert({
    tone,
    title,
    children,
    announce = false,
    className,
}: AlertProps) {
    const { t } = useI18n();
    const look = tones[tone];
    const role = announce
        ? tone === 'danger'
            ? 'alert'
            : 'status'
        : undefined;

    return (
        <div
            role={role}
            data-tone={tone}
            className={cn(
                'flex w-full items-start gap-3 rounded-md p-4',
                look.surface,
                className,
            )}
        >
            <Icon icon={look.icon} className={look.title} />
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <p className={cn('text-body-strong', look.title)}>
                    <span className="sr-only">
                        {t(`feedback.alert.prefix.${tone}`)}{' '}
                    </span>
                    {title}
                </p>
                {children ? (
                    <div className="text-body text-ink-700">{children}</div>
                ) : null}
            </div>
        </div>
    );
}
