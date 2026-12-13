// Banner 52:1293: an inline message at the top of a screen or card that stays while its condition
// lasts. Kinds Offline, AI unavailable, Sandbox, Call service down, Info. Light tint in BOTH
// themes, so its words use fixed primitives (ink/900 body, primary/700 action; index section 10),
// never theme tokens. Icon plus title, never colour alone.
// OfflineBanner shows the Offline kind from navigator.onLine inside a live region that is always
// in the page, so a screen reader hears it appear.
import { CloudOff, FlaskConical, Info, PhoneOff, Sparkles } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useOnline } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export type BannerKind =
    | 'offline'
    | 'ai_unavailable'
    | 'sandbox'
    | 'call_service_down'
    | 'info';

const kinds: Record<
    BannerKind,
    { icon: LucideIcon; surface: string; title: string }
> = {
    offline: {
        icon: CloudOff,
        surface: 'bg-warning-50',
        title: 'text-warning-700',
    },
    ai_unavailable: {
        icon: Sparkles,
        surface: 'bg-ai-50',
        title: 'text-ai-700',
    },
    sandbox: {
        icon: FlaskConical,
        surface: 'bg-warning-100',
        title: 'text-warning-700',
    },
    call_service_down: {
        icon: PhoneOff,
        surface: 'bg-danger-50',
        title: 'text-danger-700',
    },
    info: { icon: Info, surface: 'bg-info-50', title: 'text-info-600' },
};

export type BannerProps = {
    kind: BannerKind;
    /** Default words exist for every kind except info. */
    title?: string;
    message?: ReactNode;
    action?: { label: string; onClick: () => void };
    className?: string;
};

export function Banner({
    kind,
    title,
    message,
    action,
    className,
}: BannerProps) {
    const { t } = useI18n();
    const look = kinds[kind];
    const fallback = kind === 'info' ? undefined : kind;

    return (
        <div
            data-kind={kind}
            className={cn(
                'flex w-full items-start gap-3 rounded-md px-4 py-3',
                look.surface,
                className,
            )}
        >
            <Icon
                icon={look.icon}
                size="sm"
                className={cn('mt-0.5 size-5', look.title)}
            />
            <div className="flex min-w-0 flex-1 flex-col items-start gap-0.5">
                <p className={cn('text-body-strong', look.title)}>
                    {title ??
                        (fallback
                            ? t(`feedback.banner.${fallback}.title`)
                            : '')}
                </p>
                {message || fallback ? (
                    <p className="text-caption-regular text-ink-900">
                        {message ?? t(`feedback.banner.${fallback}.body`)}
                    </p>
                ) : null}
                {action ? (
                    <button
                        type="button"
                        onClick={action.onClick}
                        className="-mx-1 min-h-touch rounded-sm px-1 text-body-strong text-primary-700 hover:underline"
                    >
                        {action.label}
                    </button>
                ) : null}
            </div>
        </div>
    );
}

/** The layouts' offline slot: empty while online, the Offline banner while offline. */
export function OfflineBanner({ className }: { className?: string }) {
    const online = useOnline();

    return (
        <div role="status" className={className}>
            {online ? null : <Banner kind="offline" />}
        </div>
    );
}
