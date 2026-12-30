// One face in a call: the picture when one comes, else the first letters of the name. The sound is not here: the line plays it, also
// for somebody whose picture is switched off.
import { MicOff, VideoOff } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { initials } from '@/kit/display/avatar';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { Picture } from './line';

export function Tile({
    name,
    role,
    picture,
    isSpeaking = false,
    hasSound = true,
    isMirrored = false,
    isSmall = false,
    note,
    className,
}: {
    name: string;
    role?: string;
    picture: Picture | null;
    isSpeaking?: boolean;
    hasSound?: boolean;
    /** Our own face, as in a mirror. The others see it the right way round. */
    isMirrored?: boolean;
    isSmall?: boolean;
    /** Why there is no picture. */
    note?: string;
    className?: string;
}) {
    const { t } = useI18n();
    const video = useRef<HTMLVideoElement>(null);

    useEffect(() => {
        const element = video.current;

        if (element === null || picture === null) {
            return;
        }
        picture.attach(element);

        return () => picture.detach(element);
    }, [picture]);

    return (
        <figure
            className={cn(
                'relative flex min-h-0 min-w-0 items-center justify-center overflow-hidden rounded-lg border-2 bg-surface-sunken',
                isSpeaking ? 'border-border-focus' : 'border-border-default',
                className,
            )}
        >
            {picture === null ? (
                <span className="flex flex-col items-center gap-2 p-3 text-center">
                    <span
                        aria-hidden="true"
                        className={cn(
                            'inline-flex items-center justify-center rounded-full bg-surface-primary-subtle text-text-link',
                            isSmall
                                ? 'size-12 text-body-strong'
                                : 'size-20 text-h1',
                        )}
                    >
                        {initials(name)}
                    </span>
                    {note === undefined || isSmall ? null : (
                        <span className="inline-flex items-center gap-2 text-caption text-text-secondary">
                            <Icon icon={VideoOff} size="sm" />
                            {note}
                        </span>
                    )}
                </span>
            ) : (
                <video
                    ref={video}
                    autoPlay
                    playsInline
                    muted
                    aria-label={t('call.picture_of', { name })}
                    className={cn(
                        'size-full object-contain',
                        isMirrored && '-scale-x-100',
                    )}
                />
            )}
            <figcaption className="absolute inset-x-2 bottom-2 flex min-w-0">
                <span className="inline-flex max-w-full min-w-0 items-center gap-2 rounded-md bg-surface-card px-2 py-1 text-caption text-text-primary">
                    {hasSound ? null : (
                        <Icon
                            icon={MicOff}
                            size="sm"
                            label={t('call.sound_is_off')}
                            className="text-text-warning"
                        />
                    )}
                    <span className="truncate">{name}</span>
                    {role === undefined || isSmall ? null : (
                        <span className="shrink-0 text-text-secondary">
                            {role}
                        </span>
                    )}
                </span>
            </figcaption>
        </figure>
    );
}
