// One public health video (plan-WP-10 decisions 24 and 24a, CR-31): the player on top, the words under it, more videos
// beside it from 1024 px. The page holds no address to play: every first press asks the server for new ones.
import { Head, Link, router } from '@inertiajs/react';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { PlayRefused, VideoPlayer } from '@/kit/media/video-player';
import type { PlayAddresses } from '@/kit/media/video-player';
import { SampleDataRibbon } from '@/kit/navigation/bars';
import { Band } from '@/site/section';
import { ShareButton } from '@/site/share-button';
import { SiteShell } from '@/site/site-shell';
import { VideoPublisher } from '@/site/video-card';
import { VideoMore } from '@/site/video-more';
import type { SiteVideoPageProps } from '@/types/site-videos';

/** The prop `play` of this answer, never one the page already had: that one may be hours old after "back". */
function askForPlay(): Promise<PlayAddresses> {
    return new Promise((resolve, reject) => {
        const none = () => reject(new PlayRefused(0));

        router.visit(window.location.href, {
            only: ['play'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            showProgress: false,
            onSuccess: ({ props }) => {
                const { play } = props as Partial<SiteVideoPageProps>;
                if (play) {
                    resolve(play);
                } else {
                    none();
                }
            },
            // The player has words for each of these; the box of Inertia stays closed.
            onHttpException: ({ status, headers }) => {
                const wait = headers['retry-after'];
                reject(new PlayRefused(status, wait ? String(wait) : null));

                return false;
            },
            onNetworkError: () => {
                none();

                return false;
            },
            // After an answer this changes nothing; it settles a visit that was cancelled.
            onFinish: none,
        });
    });
}

export default function Video({
    site,
    seo,
    title,
    publisher,
    topic,
    publishedOn,
    seconds,
    healthNote,
    description,
    picture,
    bytes,
    captionsUrl,
    more,
    listHref,
}: SiteVideoPageProps) {
    const format = useFormat();
    const { locale } = useI18n();

    return (
        <SiteShell frame={site} banner={<SampleDataRibbon />}>
            <Head title={seo.title} />
            <Band className="grid items-start gap-8 pt-10 max-md:pt-4 lg:grid-cols-[minmax(0,1fr)_22rem] lg:max-xl:grid-cols-[minmax(0,1fr)_19rem]">
                <article className="flex min-w-0 flex-col gap-5">
                    <VideoPlayer
                        // Another video is another player: nothing of the one before may go on.
                        key={seo.canonical ?? title}
                        title={title}
                        seconds={seconds}
                        poster={picture?.url ?? null}
                        bytes={bytes}
                        captions={
                            captionsUrl === null
                                ? undefined
                                : { src: captionsUrl, language: locale }
                        }
                        onAsk={askForPlay}
                        allHref={listHref}
                    />
                    <header className="flex flex-col gap-2">
                        <h1 className="text-h1 break-words text-text-primary">
                            {title}
                        </h1>
                        <div className="flex flex-wrap items-center justify-between gap-x-6">
                            <p className="flex min-w-0 flex-wrap items-center gap-x-4 text-body text-text-secondary">
                                <VideoPublisher publisher={publisher} />
                                {topic === null ? null : (
                                    <Link
                                        href={topic.href}
                                        className="inline-flex min-h-touch items-center text-text-link underline underline-offset-4"
                                    >
                                        {topic.name}
                                    </Link>
                                )}
                                <time dateTime={publishedOn}>
                                    {format.date(publishedOn)}
                                </time>
                            </p>
                            {seo.canonical === null ? null : (
                                <ShareButton
                                    url={seo.canonical}
                                    title={title}
                                />
                            )}
                        </div>
                    </header>
                    {healthNote === '' ? null : (
                        <Alert tone="info" title={healthNote} />
                    )}
                    {description === null ? null : (
                        <p className="max-w-prose text-body break-words whitespace-pre-line text-text-primary">
                            {description}
                        </p>
                    )}
                </article>
                <VideoMore videos={more} listHref={listHref} />
            </Band>
        </SiteShell>
    );
}
