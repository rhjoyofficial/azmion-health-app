// What stands on the cover of a video. Apart from the player, so that a grid of covers does not carry it.
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { clockText } from './media-text';

/** The length in the corner of a cover. */
export function LengthBadge({ seconds }: { seconds: number }) {
    const { t, digits } = useI18n();
    const time = clockText(seconds, digits);

    return (
        <span className="pointer-events-none absolute right-2 bottom-2 rounded-sm bg-surface-inverse-deep px-1.5 py-0.5 text-caption text-text-on-inverse">
            <span aria-hidden>{time}</span>
            <span className="sr-only">{t('site_videos.length', { time })}</span>
        </span>
    );
}

/** A video without a cover: its title on the brand colour. The same words stand beside it, so it is not read out. */
export function CoverTile({
    title,
    large = false,
}: {
    title: string;
    large?: boolean;
}) {
    return (
        <span
            aria-hidden
            className={cn(
                'absolute inset-0 flex bg-surface-primary p-4 text-text-on-primary',
                large
                    ? 'items-start text-h1 max-md:text-h2'
                    : 'items-center justify-center text-center text-body-strong',
            )}
        >
            <span className="line-clamp-2 break-words">{title}</span>
        </span>
    );
}
