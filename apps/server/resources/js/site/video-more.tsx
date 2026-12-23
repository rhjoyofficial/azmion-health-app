// "More videos" (plan-WP-10 decision 24): beside the player from 1024 px, under the text on a phone.
import { useI18n } from '@/kit/i18n/i18n';
import type { SiteVideoCard } from '@/types/site-videos';
import { MoreLink } from './more-link';
import { VideoCard } from './video-card';

export function VideoMore({
    videos,
    listHref,
}: {
    videos: readonly SiteVideoCard[];
    listHref: string;
}) {
    const { t } = useI18n();

    return (
        <div className="flex min-w-0 flex-col gap-5">
            {videos.length === 0 ? null : (
                <section
                    aria-labelledby="more-videos"
                    className="flex flex-col gap-4"
                >
                    <h2 id="more-videos" className="text-h2 text-text-primary">
                        {t('site_videos.more')}
                    </h2>
                    <ul className="flex flex-col gap-4">
                        {videos.map((video) => (
                            <li key={video.href} className="min-w-0">
                                <VideoCard
                                    beside
                                    video={video}
                                    headingLevel={3}
                                    sizes="10rem"
                                />
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <MoreLink href={listHref}>{t('site_videos.all')}</MoreLink>
        </div>
    );
}
