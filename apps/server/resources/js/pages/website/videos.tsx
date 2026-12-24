// The public health videos of one language (plan-WP-10 decision 24, CR-31): a search, the topics, a grid of covers,
// "older" and "newest". The server decides the page and its order; while another one is on its way the
// cards give way to grey ones, and when it cannot be fetched the page offers the same visit again.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Clapperboard, SearchX } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Skeleton } from '@/kit/feedback/skeleton';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { SampleDataRibbon } from '@/kit/navigation/bars';
import { useListFocus } from '@/site/list-focus';
import { MoreLink } from '@/site/more-link';
import { Band, PageHeader } from '@/site/section';
import { SiteShell } from '@/site/site-shell';
import { VideoSearch, VideoTopics, videoQuery } from '@/site/video-filters';
import type { VideoQuery } from '@/site/video-filters';
import { VIDEO_GRID, VideoGrid } from '@/site/video-grid';
import type { SiteVideosPageProps } from '@/types/site-videos';

export default function Videos({
    site,
    seo,
    videos,
    topics,
    filters,
    listHref,
    olderCursor,
    laterPage,
    otherLanguageHref,
    blogHref,
    signedInHref,
    healthNote,
    empty,
}: SiteVideosPageProps) {
    const { t } = useI18n();
    const {
        target,
        asked: listAsked,
        cancelled,
        failed,
    } = useListFocus<HTMLElement>();
    const [state, setState] = useState<{
        phase: 'ready' | 'loading' | 'failed';
        query: VideoQuery;
    }>({ phase: 'ready', query: {} });
    const visit = (query: VideoQuery) => {
        const fail = (): false => {
            setState({ phase: 'failed', query });
            failed();

            // The page has its own words; the box of Inertia stays closed.
            return false;
        };

        return {
            onStart: () => {
                listAsked();
                setState({ phase: 'loading', query });
            },
            onCancel: cancelled,
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () =>
                setState((now) =>
                    now.phase === 'loading' ? { ...now, phase: 'ready' } : now,
                ),
        };
    };
    const show = (query: VideoQuery) =>
        router.get(listHref, query, visit(query));
    const pages = [
        ...(laterPage
            ? [{ word: 'site_videos.newest', query: videoQuery(filters) }]
            : []),
        ...(olderCursor === null
            ? []
            : [
                  {
                      word: 'site_videos.older',
                      query: videoQuery(filters, olderCursor),
                  },
              ]),
    ];

    const list =
        state.phase === 'loading' ? (
            <div role="status" aria-busy="true">
                <span className="sr-only">{t('common.loading')}</span>
                <div className={VIDEO_GRID}>
                    {Array.from({ length: 8 }, (_, index) => (
                        <Skeleton key={index} variant="card" className="h-64" />
                    ))}
                </div>
            </div>
        ) : state.phase === 'failed' ? (
            <StateBlock kind="error" onRetry={() => show(state.query)} />
        ) : videos.length === 0 ? (
            <StateBlock
                kind="empty"
                icon={SearchX}
                title={t('site_videos.no_match')}
                action={
                    <Button asChild>
                        <Link href={listHref} {...visit({})}>
                            {t('site_videos.all')}
                        </Link>
                    </Button>
                }
            />
        ) : (
            <>
                <VideoGrid videos={videos} />
                {pages.length === 0 ? null : (
                    <div className="flex flex-wrap gap-3">
                        {pages.map(({ word, query }) => (
                            <Button key={word} asChild variant="secondary">
                                <Link
                                    href={listHref}
                                    data={query}
                                    {...visit(query)}
                                >
                                    {query.cursor === undefined ? (
                                        <Icon icon={ArrowLeft} size="sm" />
                                    ) : null}
                                    {t(word)}
                                    {query.cursor === undefined ? null : (
                                        <Icon icon={ArrowRight} size="sm" />
                                    )}
                                </Link>
                            </Button>
                        ))}
                    </div>
                )}
            </>
        );

    return (
        <SiteShell frame={site} banner={<SampleDataRibbon />}>
            <Head title={seo.title} />
            <Band className="flex flex-col gap-6 pt-12 max-md:gap-5 max-md:pt-6">
                <div className="flex items-end justify-between gap-6 max-lg:flex-col max-lg:items-stretch">
                    <PageHeader
                        title={t('nav.patient.videos')}
                        summary={empty ? null : t('site_videos.intro')}
                    />
                    {empty ? null : (
                        <VideoSearch
                            listHref={listHref}
                            filters={filters}
                            onSearch={show}
                        />
                    )}
                </div>
                {empty ? (
                    <StateBlock
                        kind="empty"
                        icon={Clapperboard}
                        title={t('site_videos.empty')}
                        action={
                            <div className="flex flex-wrap justify-center gap-3">
                                {otherLanguageHref === null ? null : (
                                    <MoreLink href={otherLanguageHref}>
                                        {t('site_videos.see_other_language')}
                                    </MoreLink>
                                )}
                                <MoreLink href={blogHref}>
                                    {t('site_videos.read_blog')}
                                </MoreLink>
                            </div>
                        }
                    />
                ) : (
                    <>
                        <VideoTopics
                            topics={topics}
                            filters={filters}
                            onChoose={show}
                        />
                        <section
                            ref={target}
                            tabIndex={-1}
                            aria-label={t('nav.patient.videos')}
                            className="flex flex-col gap-6 outline-none max-md:gap-5"
                        >
                            {list}
                        </section>
                    </>
                )}
                {signedInHref === null ? null : (
                    <MoreLink href={signedInHref}>
                        {t('site_videos.sign_in')}
                    </MoreLink>
                )}
                {healthNote === '' ? null : (
                    <p className="text-caption-regular text-text-secondary">
                        {healthNote}
                    </p>
                )}
            </Band>
        </SiteShell>
    );
}
