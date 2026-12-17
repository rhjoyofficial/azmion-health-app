// StateBlock: the five non-filled states of every list and page (spec/06 F/E/L/X/P + offline).
// empty 52:1294 (optional action), loading 52:1324 (skeletons), error 52:1325 (Retry),
// partial (a named reason), offline. Words come from `common.state.*` unless the caller passes them.
import { CircleAlert, CloudOff, Inbox, TriangleAlert } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { Skeleton } from './skeleton';

export type PartialReason =
    | 'offline_cached'
    | 'ai_unavailable'
    | 'call_service_down'
    | 'switched_off';

type Common = { title?: string; message?: string; className?: string };

export type StateBlockProps = Common &
    (
        | { kind: 'empty'; action?: ReactNode; icon?: LucideIcon }
        | { kind: 'loading'; skeleton?: 'row' | 'card' | 'text'; rows?: number }
        | { kind: 'error'; onRetry?: () => void; retrying?: boolean }
        | { kind: 'partial'; reason: PartialReason; children?: ReactNode }
        | { kind: 'offline' }
    );

function Frame({
    icon,
    tone,
    title,
    message,
    role,
    className,
    children,
}: {
    icon: LucideIcon;
    tone: string;
    title: string;
    message?: string;
    role?: 'alert' | 'status';
    className?: string;
    children?: ReactNode;
}) {
    return (
        <div
            role={role}
            className={cn(
                'flex flex-col items-center gap-3 px-4 py-10 text-center',
                className,
            )}
        >
            <span
                className={cn(
                    'flex size-14 items-center justify-center rounded-full',
                    tone,
                )}
            >
                <Icon icon={icon} />
            </span>
            <p className="text-h2 text-text-primary">{title}</p>
            {message ? (
                <p className="max-w-prose text-body text-text-secondary">
                    {message}
                </p>
            ) : null}
            {children}
        </div>
    );
}

export function StateBlock(props: StateBlockProps) {
    const { t } = useI18n();
    const { title, message, className } = props;

    switch (props.kind) {
        case 'loading':
            return (
                <div
                    role="status"
                    aria-busy="true"
                    className={cn('flex flex-col gap-2', className)}
                >
                    <span className="sr-only">
                        {title ?? t('common.loading')}
                    </span>
                    {Array.from({ length: props.rows ?? 3 }, (_, index) => (
                        <Skeleton
                            key={index}
                            variant={props.skeleton ?? 'row'}
                        />
                    ))}
                </div>
            );
        case 'empty':
            return (
                <Frame
                    icon={props.icon ?? Inbox}
                    tone="bg-surface-sunken text-icon-default"
                    title={title ?? t('common.state.empty.title')}
                    message={message ?? t('common.state.empty.message')}
                    className={className}
                >
                    {props.action}
                </Frame>
            );
        case 'error':
            return (
                <Frame
                    icon={CircleAlert}
                    tone="bg-surface-danger-subtle text-text-danger"
                    title={title ?? t('common.state.error.title')}
                    message={message ?? t('common.state.error.message')}
                    role="alert"
                    className={className}
                >
                    {props.onRetry ? (
                        <Button
                            variant="secondary"
                            onClick={props.onRetry}
                            loading={props.retrying}
                        >
                            {t('common.actions.retry')}
                        </Button>
                    ) : null}
                </Frame>
            );
        case 'partial':
            return (
                <div
                    role="status"
                    className={cn(
                        'flex items-start gap-3 rounded-md bg-surface-warning-subtle p-4 text-left',
                        className,
                    )}
                >
                    <Icon icon={TriangleAlert} className="text-text-warning" />
                    <div className="flex flex-col gap-1">
                        <p className="text-body-strong text-text-primary">
                            {title ?? t('common.state.partial.title')}
                        </p>
                        <p className="text-body text-text-secondary">
                            {message ??
                                t(`common.state.partial.${props.reason}`)}
                        </p>
                        {props.children}
                    </div>
                </div>
            );
        case 'offline':
            return (
                <Frame
                    icon={CloudOff}
                    tone="bg-surface-sunken text-icon-default"
                    title={title ?? t('common.state.offline.title')}
                    message={message ?? t('common.state.offline.message')}
                    role="status"
                    className={className}
                />
            );
    }
}
