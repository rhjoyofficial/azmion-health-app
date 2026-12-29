// The room itself: the faces, what is wrong with the line, and the buttons under it. Both pages show it. While the two may not hear
// each other yet, everybody sees who is there and no picture of anybody (plan-WP-16 decision 8).
import {
    Camera,
    CameraOff,
    LogOut,
    Mic,
    MicOff,
    SwitchCamera,
    Volume2,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { CallPage, CallPerson, CallState } from '@/types/calls-pages';
import { formatClock } from '@/kit/booking/clock';
import { secondsBetween, useServerNow } from './clock';
import type { Seen } from './line';
import { NetworkBar } from './network-bar';
import type { CallRoomStore, CallView } from './room-store';
import { Tile } from './tile';

type Face = { person: CallPerson; seen: Seen | null };

/** Who is in the room besides me: names from our server, pictures from the line. The one the call is with stands first. */
export function facesOf(
    state: CallState,
    others: Seen[],
    isDoctor: boolean,
): Face[] {
    const weight = ({ person }: Face) =>
        isDoctor
            ? ['patient', 'guardian', 'caregiver'].indexOf(person.role) + 1 || 9
            : person.role === 'doctor'
              ? 0
              : 5;

    return state.people
        .filter((person) => !person.isMe)
        .map((person) => ({
            person,
            seen: others.find((one) => one.place === person.place) ?? null,
        }))
        .sort((one, two) => weight(one) - weight(two));
}

export function useNames(): (person: CallPerson) => string {
    const { t } = useI18n();

    return (person) => person.name ?? t(`call.role.${person.role}`);
}

function Control({
    icon,
    label,
    onPress,
    variant = 'secondary',
}: {
    icon: LucideIcon;
    label: string;
    onPress: () => void;
    variant?: 'secondary' | 'danger';
}) {
    return (
        <Button
            variant={variant}
            icon={icon}
            onClick={onPress}
            className="h-auto min-h-touch min-w-0 flex-1 flex-col gap-1 px-2 py-2 text-caption whitespace-normal sm:flex-none sm:flex-row sm:px-4 sm:text-button"
        >
            {label}
        </Button>
    );
}

export function CallClock({ state }: { state: CallState }) {
    const { t, digits } = useI18n();
    const now = useServerNow(state.now);
    const since = state.room?.hearsSince;

    if (since === null || since === undefined) {
        return null;
    }
    const left =
        state.room?.endsAt === null || state.room === null
            ? null
            : secondsBetween(now, state.room.endsAt);

    return (
        <p className="flex flex-wrap items-baseline gap-x-3 text-body text-text-secondary">
            <span>
                {t('call.clock')}{' '}
                <strong
                    role="timer"
                    className="text-body-strong text-text-primary tabular-nums"
                >
                    {formatClock(secondsBetween(since, now), digits)}
                </strong>
            </span>
            {left !== null && left <= 300 ? (
                <span role="status" className="text-text-warning">
                    {t('call.ends_soon', {
                        minutes: Math.max(1, Math.ceil(left / 60)),
                    })}
                </span>
            ) : null}
        </p>
    );
}

export function Stage({
    page,
    view,
    room,
    ending,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
    /** The button that ends it, for the doctor; the others only leave. */
    ending?: ReactNode;
}) {
    const { t } = useI18n();
    const nameOf = useNames();
    const { state, mine, line } = view;
    const isDoctor = page.role === 'doctor';
    const isVideo = page.consult.mode === 'video';
    const hears = state.room !== null && state.room.hearsSince !== null;
    const [first, ...rest] = facesOf(state, line?.others ?? [], isDoctor);
    const noPicture = (seen: Seen | null): string | undefined =>
        !isVideo
            ? undefined
            : !hears
              ? t('call.no_picture.not_yet')
              : seen?.sendsPicture === true
                ? line?.network.down === 'on'
                    ? t('call.no_picture.coming')
                    : t('call.no_picture.weak')
                : t('call.no_picture.paused');

    return (
        <section
            aria-label={t('call.room')}
            className="flex min-w-0 flex-col gap-4"
        >
            <CallClock state={state} />
            <div className="relative h-[60svh] max-h-[40rem] min-h-72 min-w-0">
                {first === undefined ? (
                    <div className="flex size-full items-center justify-center rounded-lg border-2 border-border-default bg-surface-sunken p-6 text-center text-body text-text-secondary">
                        {t('call.alone')}
                    </div>
                ) : (
                    <Tile
                        name={nameOf(first.person)}
                        role={t(`call.role.${first.person.role}`)}
                        picture={hears ? (first.seen?.picture ?? null) : null}
                        isSpeaking={hears && first.seen?.isSpeaking === true}
                        hasSound={!hears || first.seen?.hasSound !== false}
                        note={noPicture(first.seen)}
                        className="size-full"
                    />
                )}
                <div className="absolute top-2 right-2 h-32 w-24 sm:h-40 sm:w-32">
                    <Tile
                        name={t('call.you')}
                        picture={
                            mine.pictureOn && line?.network.up !== 'off'
                                ? mine.picture
                                : null
                        }
                        hasSound={mine.soundOn}
                        isMirrored={mine.facing === 'user'}
                        isSmall
                        className="size-full"
                    />
                </div>
            </div>
            {rest.length === 0 ? null : (
                <ul
                    className="grid grid-cols-2 gap-3 sm:grid-cols-4"
                    aria-label={t('call.others')}
                >
                    {rest.map(({ person, seen }) => (
                        <li key={person.place} className="h-32 min-w-0">
                            <Tile
                                name={nameOf(person)}
                                picture={hears ? (seen?.picture ?? null) : null}
                                isSpeaking={hears && seen?.isSpeaking === true}
                                hasSound={!hears || seen?.hasSound !== false}
                                isSmall
                                className="size-full"
                            />
                        </li>
                    ))}
                </ul>
            )}
            {line?.needsTap === true ? (
                <Button icon={Volume2} onClick={room.startSound} block>
                    {t('call.tap_for_sound')}
                </Button>
            ) : null}
            <NetworkBar view={view} room={room} isVideo={isVideo} />
            <div
                className="flex flex-wrap items-stretch gap-2"
                role="group"
                aria-label={t('call.buttons')}
            >
                <Control
                    icon={mine.soundOn ? Mic : MicOff}
                    label={t(
                        mine.soundOn
                            ? 'call.control.sound_off'
                            : 'call.control.sound_on',
                    )}
                    onPress={() => void room.setSound(!mine.soundOn)}
                />
                {isVideo ? (
                    <Control
                        icon={mine.pictureOn ? Camera : CameraOff}
                        label={t(
                            mine.pictureOn
                                ? 'call.control.picture_off'
                                : 'call.control.picture_on',
                        )}
                        onPress={() => void room.setPicture(!mine.pictureOn)}
                    />
                ) : null}
                {isVideo && mine.picture !== null && mine.pictureOn ? (
                    <Control
                        icon={SwitchCamera}
                        label={t('call.control.turn')}
                        onPress={() => void room.turnCamera()}
                    />
                ) : null}
                <Control
                    icon={LogOut}
                    label={t('call.control.leave')}
                    onPress={() => void room.leave()}
                />
                {ending}
            </div>
            {mine.soundOn ? null : (
                <p
                    role="status"
                    className="flex items-center gap-2 text-body text-text-warning"
                >
                    <Icon icon={MicOff} size="sm" />
                    {t('call.muted')}
                </p>
            )}
        </section>
    );
}
