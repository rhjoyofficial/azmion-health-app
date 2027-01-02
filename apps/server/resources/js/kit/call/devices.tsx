// Before the call: does the camera work, does the microphone work, and the one button "Join" (plan-WP-16 decision 13). The browser asks
// for the devices in the tap, and the same tap lets it play the sound of the others later.
import {
    Camera,
    CameraOff,
    Copy,
    Mic,
    PhoneCall,
    SwitchCamera,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';
import type { CallRoomStore, CallView } from './room-store';
import { Tile } from './tile';

/** Facebook, Messenger and Instagram open links in a window of their own, where the camera may not work. */
export function isInsideAnApp(agent: string): boolean {
    return /FBAN|FBAV|FB_IAB|Instagram|Messenger/i.test(agent);
}

export function OpenInBrowser() {
    const { t } = useI18n();
    const [isCopied, setCopied] = useState(false);
    const isApple = /iPhone|iPad/i.test(navigator.userAgent);
    const copy = () =>
        navigator.clipboard?.writeText(window.location.href).then(
            () => setCopied(true),
            () => setCopied(false),
        );

    return (
        <Alert
            tone="warning"
            title={t(isApple ? 'call.in_app.apple' : 'call.in_app.other')}
        >
            <p>{t('call.in_app.how')}</p>
            <Button
                variant="secondary"
                size="sm"
                icon={Copy}
                onClick={() => void copy()}
                className="mt-2"
            >
                {t(isCopied ? 'call.in_app.copied' : 'call.in_app.copy')}
            </Button>
        </Alert>
    );
}

export function DeviceCheck({
    page,
    view,
    room,
    mayJoin,
    joinLabel,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
    /** The waiting room is open. */
    mayJoin: boolean;
    joinLabel: string;
}) {
    const { t } = useI18n();
    const { mine, phase } = view;
    const isVideo = page.consult.mode === 'video';
    const isEntering = phase === 'entering';

    return (
        <section
            aria-label={t('call.devices.title')}
            className="flex min-w-0 flex-col gap-4"
        >
            {isInsideAnApp(navigator.userAgent) ? <OpenInBrowser /> : null}
            {isVideo ? (
                <Tile
                    name={t('call.you')}
                    picture={mine.pictureOn ? mine.picture : null}
                    hasSound={mine.soundOn}
                    isMirrored={mine.facing === 'user'}
                    note={t(
                        mine.pictureOn
                            ? 'call.devices.not_yet'
                            : 'call.devices.picture_off',
                    )}
                    className="h-64 w-full sm:h-80"
                />
            ) : null}
            {isVideo && !page.media.startsWithPicture && !mine.pictureOn ? (
                <p className="text-body text-text-secondary">
                    {t('call.devices.low_data')}
                </p>
            ) : null}
            {mine.soundFault === null ? null : (
                <Alert
                    tone="danger"
                    announce
                    title={t(`call.fault.sound.${mine.soundFault}`)}
                >
                    <p>
                        {t(
                            mine.soundFault === 'denied'
                                ? 'call.fault.allow'
                                : 'call.fault.again',
                        )}
                    </p>
                </Alert>
            )}
            {mine.pictureFault === null || mine.soundFault !== null ? null : (
                <Alert
                    tone="warning"
                    announce
                    title={t(`call.fault.picture.${mine.pictureFault}`)}
                >
                    <p>{t('call.fault.sound_only')}</p>
                </Alert>
            )}
            {mine.hasSound ? (
                <p
                    role="status"
                    className="flex items-center gap-2 text-body text-text-success"
                >
                    <Mic aria-hidden="true" className="size-5" />
                    {t(
                        mine.picture === null
                            ? 'call.devices.sound_works'
                            : 'call.devices.both_work',
                    )}
                </p>
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button
                    icon={PhoneCall}
                    loading={isEntering}
                    disabled={!mayJoin}
                    onClick={() => void room.join()}
                    className="max-sm:w-full"
                >
                    {joinLabel}
                </Button>
                {mine.hasSound ? null : (
                    <Button
                        variant="secondary"
                        icon={mine.pictureOn ? Camera : Mic}
                        loading={mine.isOpening && !isEntering}
                        onClick={() => void room.openDevices()}
                        className="max-sm:w-full"
                    >
                        {t(
                            mine.pictureOn
                                ? 'call.devices.check'
                                : 'call.devices.check_sound',
                        )}
                    </Button>
                )}
                {isVideo ? (
                    <Button
                        variant="ghost"
                        icon={mine.pictureOn ? CameraOff : Camera}
                        aria-pressed={!mine.pictureOn}
                        onClick={() => void room.setPicture(!mine.pictureOn)}
                    >
                        {t(
                            mine.pictureOn
                                ? 'call.devices.without_picture'
                                : 'call.control.picture_on',
                        )}
                    </Button>
                ) : null}
                {mine.picture !== null && mine.pictureOn ? (
                    <Button
                        variant="ghost"
                        icon={SwitchCamera}
                        onClick={() => void room.turnCamera()}
                    >
                        {t('call.control.turn')}
                    </Button>
                ) : null}
            </div>
        </section>
    );
}
