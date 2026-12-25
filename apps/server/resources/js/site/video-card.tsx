// One health video in a list (plan-WP-10 decision 24; Figma WB-30 and WB-31 for the look of a card): the cover with
// the length in its corner, the title, who made it, the topic and the day. The whole card opens the video,
// through the one link in its title.
import { Link } from '@inertiajs/react';
import { CoverTile, LengthBadge } from '@/kit/media/cover';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { SiteVideoCard, SiteVideoPublisher } from '@/types/site-videos';
import { SitePhoto } from './site-photo';

/** The name, and the number of a doctor. */
export function VideoPublisher({
    publisher: { name, bmdcNumber },
}: {
    publisher: SiteVideoPublisher;
}) {
    const { t } = useI18n();

    return (
        <span className="break-words">
            {name}
            {bmdcNumber === null
                ? null
                : ` · ${t('site_videos.bmdc', { number: bmdcNumber })}`}
        </span>
    );
}

export function VideoCard({
    video,
    headingLevel,
    beside = false,
    sizes,
}: {
    video: SiteVideoCard;
    headingLevel: 2 | 3;
    /** The cover stands left of the words, small: the "More videos" of a video. */
    beside?: boolean;
    sizes: string;
}) {
    const format = useFormat();
    const Heading = `h${headingLevel}` as const;

    return (
        <article
            className={cn(
                'group relative flex w-full min-w-0',
                beside
                    ? 'items-start gap-3'
                    : 'flex-col overflow-hidden rounded-lg border border-border-default bg-surface-card transition-shadow hover:shadow-raised motion-reduce:transition-none',
            )}
        >
            <div
                className={cn(
                    'relative aspect-video overflow-hidden',
                    beside && 'w-40 shrink-0 rounded-md max-[22rem]:w-28',
                )}
            >
                {video.picture ? (
                    <SitePhoto
                        picture={video.picture}
                        sizes={sizes}
                        className="size-full"
                    />
                ) : (
                    <CoverTile title={video.title} />
                )}
                <LengthBadge seconds={video.seconds} />
            </div>
            <div
                className={cn(
                    'flex min-w-0 flex-1 flex-col gap-1',
                    beside ? 'py-0.5' : 'p-4',
                )}
            >
                {/* Two lines keep the cards even; with large text they would cut nearly every title (decision 34). */}
                <Heading className="line-clamp-2 text-body-strong break-words text-text-primary in-[.large-text]:line-clamp-none">
                    <Link
                        href={video.href}
                        className="underline-offset-4 group-hover:underline after:absolute after:inset-0"
                    >
                        {video.title}
                    </Link>
                </Heading>
                <p className="text-caption-regular text-text-secondary">
                    <VideoPublisher publisher={video.publisher} />
                </p>
                <p className="text-caption-regular break-words text-text-secondary">
                    {video.topic === null ? null : `${video.topic} · `}
                    <time dateTime={video.publishedOn}>
                        {format.date(video.publishedOn)}
                    </time>
                </p>
            </div>
        </article>
    );
}
