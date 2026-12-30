// WB-32, the health videos of a signed-in patient (plan-WP-23 decision 20): one language at a time, a search, the topics, a grid of
// covers. The look is that of the website, the frame that of the account.
import { Head, Link, router } from '@inertiajs/react';
import { Clapperboard, SearchX } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Skeleton } from '@/kit/feedback/skeleton';
import { StateBlock } from '@/kit/feedback/state-block';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { useI18n } from '@/kit/i18n/i18n';
import { useListFocus } from '@/site/list-focus';
import { VideoSearch, VideoTopics, videoQuery } from '@/site/video-filters';
import type { VideoQuery } from '@/site/video-filters';
import { VIDEO_GRID, VideoGrid } from '@/site/video-grid';
import type {
    PatientVideosPageProps,
    VideoLanguage,
} from '@/types/patient-videos';

/** Each language is written in itself, so nobody has to read the other one to find it. */
const LANGUAGES: { value: VideoLanguage; label: string }[] = [
    { value: 'bn', label: 'বাংলা' },
    { value: 'en', label: 'English' },
];

type Query = VideoQuery & { language: VideoLanguage };

export default function PatientVideos({
    videos,
    topics,
    filters,
    listHref,
    olderCursor,
    laterPage,
    healthNote,
    empty,
}: PatientVideosPageProps) {
    const { t } = useI18n();
    const {
        target,
        asked,
        cancelled,
        failed: focusFailed,
    } = useListFocus<HTMLElement>();
    const [state, setState] = useState<{
        phase: 'ready' | 'loading' | 'failed';
        query: Query;
    }>({ phase: 'ready', query: { language: filters.language } });
    const title = t('nav.patient.videos');

    const show = (
        query: VideoQuery,
        language: VideoLanguage = filters.language,
    ) => {
        const full = { ...query, language };
        const fail = (): false => {
            setState({ phase: 'failed', query: full });
            focusFailed();

            // The page has its own words; the box of Inertia stays closed.
            return false;
        };
        router.get(listHref, full, {
            onStart: () => {
                asked();
                setState({ phase: 'loading', query: full });
            },
            onCancel: cancelled,
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () =>
                setState((now) =>
                    now.phase === 'loading' ? { ...now, phase: 'ready' } : now,
                ),
        });
    };

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="videos"
            actingFor={null}
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-6 max-md:gap-5">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <SegmentedControl
                        label={t('videos.language')}
                        options={LANGUAGES}
                        value={filters.language}
                        // A topic or a word of one language finds little in the other.
                        onChange={(language) => show({}, language)}
                        className="[&_[role=radio]]:min-h-touch"
                    />
                    {empty ? null : (
                        <VideoSearch
                            listHref={listHref}
                            filters={filters}
                            onSearch={show}
                        />
                    )}
                </div>
                {empty ? null : (
                    <VideoTopics
                        topics={topics}
                        filters={filters}
                        onChoose={show}
                    />
                )}
                <section
                    ref={target}
                    tabIndex={-1}
                    aria-label={title}
                    className="flex flex-col gap-6 outline-none max-md:gap-5"
                >
                    {state.phase === 'loading' ? (
                        <div role="status" aria-busy="true">
                            <span className="sr-only">
                                {t('common.loading')}
                            </span>
                            <div className={VIDEO_GRID}>
                                {Array.from({ length: 4 }, (_, index) => (
                                    <Skeleton
                                        key={index}
                                        variant="card"
                                        className="h-64"
                                    />
                                ))}
                            </div>
                        </div>
                    ) : state.phase === 'failed' ? (
                        <StateBlock
                            kind="error"
                            onRetry={() =>
                                show(state.query, state.query.language)
                            }
                        />
                    ) : empty ? (
                        <StateBlock
                            kind="empty"
                            icon={Clapperboard}
                            title={t('videos.empty')}
                            message={t('videos.empty_hint')}
                        />
                    ) : videos.length === 0 ? (
                        <StateBlock
                            kind="empty"
                            icon={SearchX}
                            title={t('site_videos.no_match')}
                            message={t('videos.no_match_hint')}
                            action={
                                <Button onClick={() => show({})}>
                                    {t('site_videos.all')}
                                </Button>
                            }
                        />
                    ) : (
                        <>
                            <VideoGrid videos={videos} />
                            <div className="flex flex-wrap gap-3">
                                {laterPage ? (
                                    <Button
                                        variant="secondary"
                                        onClick={() =>
                                            show(videoQuery(filters))
                                        }
                                    >
                                        {t('site_videos.newest')}
                                    </Button>
                                ) : null}
                                {olderCursor === null ? null : (
                                    <Button
                                        variant="secondary"
                                        onClick={() =>
                                            show(
                                                videoQuery(
                                                    filters,
                                                    olderCursor,
                                                ),
                                            )
                                        }
                                    >
                                        {t('site_videos.older')}
                                    </Button>
                                )}
                            </div>
                        </>
                    )}
                </section>
                {healthNote === '' ? null : (
                    <p className="text-caption-regular text-text-secondary">
                        {healthNote}
                    </p>
                )}
                <Link
                    href="/app"
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('videos.home')}
                </Link>
            </div>
        </AuthWorkArea>
    );
}
