// "Weak network, sound only" (plan-WP-16 decision 15), and "Connecting again". The picture comes back when somebody asks for it, never
// by itself.
import { SignalLow, SignalHigh } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Spinner } from '@/kit/feedback/spinner';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { CallRoomStore, CallView } from './room-store';

function Line({
    tone,
    icon,
    children,
    action,
}: {
    tone: 'warning' | 'info';
    icon: ReactNode;
    children: ReactNode;
    action?: ReactNode;
}) {
    return (
        <div
            className={
                tone === 'warning'
                    ? 'flex flex-wrap items-center gap-3 rounded-md bg-surface-warning-subtle px-4 py-3 text-text-warning'
                    : 'flex flex-wrap items-center gap-3 rounded-md bg-surface-info-subtle px-4 py-3 text-text-info'
            }
        >
            {icon}
            <p className="min-w-0 flex-1 text-body">{children}</p>
            {action}
        </div>
    );
}

export function NetworkBar({
    view,
    room,
    isVideo,
}: {
    view: CallView;
    room: CallRoomStore;
    isVideo: boolean;
}) {
    const { t } = useI18n();
    const { line, phase, mine } = view;
    const isAway = phase === 'coming_back' || line?.status === 'reconnecting';
    const down = line?.network.down ?? 'on';
    const up =
        mine.pictureOn && mine.picture !== null
            ? (line?.network.up ?? 'on')
            : 'on';

    // The region is always there, so a screen reader hears what comes into it.
    return (
        <div role="status" className="flex flex-col gap-2 empty:hidden">
            {isAway ? (
                <Line tone="warning" icon={<Spinner decorative size="sm" />}>
                    {t('call.network.again')}
                </Line>
            ) : null}
            {!isVideo || isAway || down === 'on' ? null : (
                <Line
                    tone={down === 'off' ? 'warning' : 'info'}
                    icon={
                        <Icon icon={down === 'off' ? SignalLow : SignalHigh} />
                    }
                    action={
                        down === 'offered' ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={room.takePictures}
                            >
                                {t('call.network.take')}
                            </Button>
                        ) : undefined
                    }
                >
                    {t(
                        down === 'off'
                            ? 'call.network.down'
                            : 'call.network.good',
                    )}
                </Line>
            )}
            {!isVideo || isAway || up === 'on' ? null : (
                <Line
                    tone={up === 'off' ? 'warning' : 'info'}
                    icon={<Icon icon={up === 'off' ? SignalLow : SignalHigh} />}
                    action={
                        up === 'offered' ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={() => void room.sendPicture()}
                            >
                                {t('call.network.send')}
                            </Button>
                        ) : undefined
                    }
                >
                    {t(
                        up === 'off'
                            ? 'call.network.up'
                            : 'call.network.good_up',
                    )}
                </Line>
            )}
        </div>
    );
}
