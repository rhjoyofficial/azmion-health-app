// The grid of the health videos (plan-WP-10 decision 24): four in a row at 1440, three at 1024, two at 640, one on a phone.
import type { SiteVideoCard } from '@/types/site-videos';
import { VideoCard } from './video-card';

export const VIDEO_GRID =
    'grid gap-6 sm:grid-cols-2 sm:gap-4 lg:grid-cols-3 xl:grid-cols-4';

export function VideoGrid({ videos }: { videos: readonly SiteVideoCard[] }) {
    return (
        <ul className={VIDEO_GRID}>
            {videos.map((video) => (
                <li key={video.href} className="flex min-w-0">
                    <VideoCard
                        video={video}
                        headingLevel={2}
                        sizes="(min-width: 80rem) 18rem, (min-width: 64rem) 33vw, (min-width: 40rem) 50vw, 100vw"
                    />
                </li>
            ))}
        </ul>
    );
}
