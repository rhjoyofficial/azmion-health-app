// AD-69, the approval of doctors' videos (plan-WP-23 decision 15): what waits on the left, the longest first; the open video on the
// right with everything the decision needs. A yes needs all six ticks, a no needs a note. The answer carries the version that was
// watched, so nobody approves what they have not seen.
import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Button } from '@/kit/actions/button';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { useName } from '@/kit/doctors/own-parts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminPage } from '@/kit/layouts/admin-page';
import {
    StaleVideo,
    VideoCard,
    VideoFacts,
    VideoPreviewPlayer,
} from '@/kit/media/video-parts';
import { useVideoSend } from '@/kit/media/video-send';
import type { VideoWrite } from '@/kit/media/video-send';
import { cn } from '@/lib/utils';
import type {
    ReviewQueueRow,
    VideoReviewPageProps,
    VideoToReview,
} from '@/types/admin-videos';
import {
    ReasonQuestion,
    Rounds,
    SameFilmHere,
    StillLive,
    fullName,
    useSaidAfterMark,
} from './parts';

const NO_FILTERS = { filters: [], sorts: [] };

export default function ReviewVideos({ queue, open }: VideoReviewPageProps) {
    const { t } = useI18n();
    const { url } = usePage();
    const [listHref] = url.split('?') as [string];
    // A video was asked for and none is open: it does not wait any more.
    const isAsked = new URLSearchParams(url.slice(listHref.length)).has(
        'video',
    );
    const isEmpty = queue.data.length === 0;
    const shown = open?.version ?? (isAsked ? 'gone' : 'none');
    const place = useRef<HTMLDivElement>(null);
    const seen = useRef(shown);

    // Another video, or none after the answer: whoever reads or types is led there, not left on a button that is gone.
    useEffect(() => {
        if (seen.current !== shown) {
            seen.current = shown;
            // The heading of the open video; the place itself when there is none.
            (
                place.current?.querySelector<HTMLElement>('h2[tabindex]') ??
                place.current
            )?.focus();
        }
    }, [shown]);

    return (
        <AdminPage
            title={t('admin_videos.review.title')}
            description={t('admin_videos.review.intro')}
        >
            <StaleVideo />
            <div
                className={cn(
                    'grid items-start gap-6',
                    !isEmpty && 'lg:grid-cols-[20rem_minmax(0,1fr)]',
                )}
            >
                {isEmpty ? null : (
                    <Queue
                        queue={queue}
                        url={url}
                        // On a phone one thing at a time: the list, or the video.
                        className={
                            open !== null || isAsked
                                ? 'max-lg:hidden'
                                : undefined
                        }
                    />
                )}
                <div
                    ref={place}
                    tabIndex={-1}
                    className="flex min-w-0 flex-col gap-6 outline-none"
                >
                    {open !== null || isAsked ? (
                        <Link
                            href={listHref}
                            preserveState
                            className={cn(
                                'inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline',
                                open !== null && !isEmpty && 'lg:hidden',
                            )}
                        >
                            <Icon icon={ArrowLeft} size="sm" />
                            {t('admin_videos.review.queue_back')}
                        </Link>
                    ) : null}
                    {open !== null ? (
                        <OpenVideo
                            key={open.version}
                            video={open}
                            backHref={listHref}
                        />
                    ) : isAsked ? (
                        <StateBlock
                            kind="empty"
                            title={t('admin_videos.review.gone')}
                            message={t('admin_videos.review.gone_text')}
                        />
                    ) : isEmpty ? (
                        <StateBlock
                            kind="empty"
                            title={t('admin_videos.review.empty')}
                            message={t('admin_videos.review.empty_text')}
                        />
                    ) : (
                        <div className="max-lg:hidden">
                            <StateBlock
                                kind="empty"
                                title={t('admin_videos.review.choose')}
                                message={t('admin_videos.review.choose_text')}
                            />
                        </div>
                    )}
                </div>
            </div>
        </AdminPage>
    );
}

function Queue({
    queue,
    url,
    className,
}: {
    queue: VideoReviewPageProps['queue'];
    url: string;
    className?: string;
}) {
    const { t } = useI18n();
    const list = useCursorList<ReviewQueueRow>('queue', queue, NO_FILTERS);

    return (
        <VideoCard title={t('admin_videos.review.queue')} className={className}>
            <ul
                aria-label={t('admin_videos.review.queue')}
                className="flex flex-col gap-2"
            >
                {list.rows.map((row) => (
                    <QueueItem
                        key={row.href}
                        row={row}
                        isOpen={row.href === url}
                    />
                ))}
            </ul>
            {list.hasMore ? (
                <LoadMore
                    onClick={list.loadMore}
                    loading={list.loadingMore}
                    failed={list.moreFailed}
                />
            ) : null}
        </VideoCard>
    );
}

function QueueItem({ row, isOpen }: { row: ReviewQueueRow; isOpen: boolean }) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useName();

    return (
        <li
            className={cn(
                'flex flex-col items-start gap-1 rounded-md border-l-4 p-3',
                isOpen
                    ? 'border-border-focus bg-surface-primary-subtle'
                    : 'border-transparent',
            )}
        >
            <Link
                href={row.href}
                // The page stays, so that it can lead the focus to the video.
                preserveState
                aria-current={isOpen ? 'true' : undefined}
                className="flex min-h-touch items-center text-body-strong break-words text-text-link underline-offset-4 hover:underline"
            >
                {row.title}
            </Link>
            <span className="text-small text-text-primary">
                {fullName(row.doctor)}
            </span>
            <VideoFacts
                topic={nameOf(row.topic)}
                language={row.language}
                seconds={row.seconds}
            />
            <span className="text-small text-text-secondary">
                {t('admin_videos.review.since', {
                    date: format.dateTime(row.submittedAt),
                })}
            </span>
            {row.isAgain ? (
                <Badge tone="warning">{t('admin_videos.review.again')}</Badge>
            ) : null}
        </li>
    );
}

function OpenVideo({
    video,
    backHref,
}: {
    video: VideoToReview;
    backHref: string;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useName();
    const { takenOffBefore } = video;

    return (
        <>
            <VideoCard title={video.title}>
                <VideoFacts
                    topic={nameOf(video.topic)}
                    language={video.language}
                    seconds={video.seconds}
                />
                {takenOffBefore === null ? null : (
                    <Alert
                        tone="danger"
                        title={
                            takenOffBefore.by === null
                                ? t('admin_videos.review.taken_off', {
                                      date: format.date(takenOffBefore.at),
                                  })
                                : t('admin_videos.review.taken_off_by', {
                                      name: takenOffBefore.by,
                                      date: format.date(takenOffBefore.at),
                                  })
                        }
                    >
                        <p className="break-words whitespace-pre-line">
                            {takenOffBefore.reason}
                        </p>
                    </Alert>
                )}
                <SameFilmHere at={video.sameFilmTakenOffAt} />
                {video.isClosedFilm ? (
                    <Alert
                        tone="danger"
                        title={t('admin_videos.review.closed')}
                    />
                ) : video.isKnownFilm ? (
                    <Alert
                        tone="warning"
                        title={t('admin_videos.review.known')}
                    />
                ) : null}
                <StillLive videos={video.stillLive} />
                <VideoPreviewPlayer
                    preview={video.preview}
                    title={video.title}
                    seconds={video.seconds}
                    language={video.language}
                    backHref={backHref}
                />
                <p className="max-w-prose text-body break-words whitespace-pre-line text-text-primary">
                    {video.description ??
                        t('videos_common.form.description_none')}
                </p>
            </VideoCard>
            <div className="grid items-start gap-6 xl:grid-cols-2">
                <Doctor video={video} />
                <VideoCard title={t('admin_videos.rounds')}>
                    <Rounds rounds={video.rounds} />
                </VideoCard>
            </div>
            {video.answer === null ? (
                <Alert
                    tone="info"
                    title={t('videos_common.problem.own_video')}
                />
            ) : (
                // Another version is another video: its ticks start again.
                <Decision
                    key={video.version}
                    video={video}
                    answer={video.answer}
                />
            )}
        </>
    );
}

function Doctor({ video }: { video: VideoToReview }) {
    const { t } = useI18n();
    const format = useFormat();
    const { doctor } = video;
    const name = fullName(doctor);

    return (
        <VideoCard title={t('admin_videos.review.doctor')}>
            <div className="flex items-start gap-4">
                {doctor.photoSmallUrl === null ? null : (
                    <img
                        src={doctor.photoSmallUrl}
                        alt={t('admin_videos.review.photo', { name })}
                        className="size-16 shrink-0 rounded-full bg-surface-sunken object-cover"
                        referrerPolicy="no-referrer"
                    />
                )}
                <div className="flex min-w-0 flex-col gap-0.5 text-body text-text-primary">
                    <span className="text-body-strong break-words">{name}</span>
                    <span>
                        {t('admin_videos.bmdc', { number: doctor.bmdcNumber })}
                    </span>
                    <span className="text-text-secondary">
                        {doctor.registeredUntil === null
                            ? t('admin_videos.review.registered_unknown')
                            : t('admin_videos.review.registered_until', {
                                  date: format.date(doctor.registeredUntil),
                              })}
                    </span>
                </div>
            </div>
            <p className="text-body text-text-primary">
                {t('admin_videos.review.promised', {
                    date: format.date(video.promisedAt),
                })}
            </p>
            <p className="text-body text-text-primary">
                {t(
                    video.website.isAllowed
                        ? 'admin_videos.review.website_yes'
                        : 'admin_videos.review.website_no',
                )}
            </p>
            {doctor.isListed ? null : (
                <Alert
                    tone="warning"
                    title={t('admin_videos.review.not_listed')}
                />
            )}
        </VideoCard>
    );
}

function Decision({ video, answer }: { video: VideoToReview; answer: string }) {
    const { t } = useI18n();
    const { url } = usePage();
    const { send, busy, errors, setErrors } = useVideoSend();
    const saidAfterMark = useSaidAfterMark();
    const [checks, setChecks] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(video.checks.map(({ key }) => [key, false])),
    );
    const [isSendingBack, setSendingBack] = useState(false);
    const close = () => {
        setSendingBack(false);
        setErrors({});
    };
    const reply = (
        decision: 'approved' | 'sent_back',
        note: string | null,
        isPersonShown: boolean,
        said: VideoWrite['said'],
    ) =>
        send(
            {
                name: decision,
                method: 'post',
                url: answer,
                data: {
                    decision,
                    checks,
                    note,
                    person_shown: isPersonShown,
                    version: video.version,
                },
                withKey: true,
                // What waits still, without this one. After the mark the page of the video: it knows whether the film lives elsewhere.
                doneAt: isPersonShown ? video.page : url.split('?')[0]!,
                said,
            },
            { onDone: close, onStale: close },
        );
    const missing = video.checks.find(({ key }) => !checks[key]);
    const approve = () => {
        if (missing !== undefined) {
            // Drawn before the focus comes: a screen reader reads the words with the box.
            flushSync(() =>
                setErrors({
                    checks: t('videos_common.problem.checks_missing'),
                }),
            );
            document.getElementById(`check-${missing.key}`)?.focus();

            return;
        }

        reply('approved', null, false, t('admin_videos.review.approved'));
    };

    return (
        <VideoCard title={t('admin_videos.review.checks')}>
            {isSendingBack ? null : (
                <OtherErrors errors={errors} fields={['checks']} />
            )}
            <div
                role="group"
                aria-label={t('admin_videos.review.checks')}
                className="flex flex-col gap-1"
            >
                {video.checks.map(({ key, text }) => (
                    <Checkbox
                        key={key}
                        id={`check-${key}`}
                        label={text}
                        error={key === missing?.key ? errors.checks : undefined}
                        checked={checks[key]}
                        onCheckedChange={(checked) =>
                            setChecks((now) => ({
                                ...now,
                                [key]: checked === true,
                            }))
                        }
                    />
                ))}
            </div>
            {video.website.isAllowed && video.website.lacksCaptions ? (
                <Alert
                    tone="info"
                    title={t('admin_videos.review.no_captions')}
                />
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button
                    variant="secondary"
                    onClick={() => {
                        setErrors({});
                        setSendingBack(true);
                    }}
                >
                    {t('admin_videos.review.send_back')}
                </Button>
                {video.isClosedFilm ? null : (
                    <Button loading={busy === 'approved'} onClick={approve}>
                        {t('admin_videos.review.approve')}
                    </Button>
                )}
            </div>
            {isSendingBack ? (
                <ReasonQuestion
                    title={t('admin_videos.review.send_back_title')}
                    description={t('admin_videos.review.send_back_text')}
                    label={t('admin_videos.note')}
                    confirmLabel={t('admin_videos.review.send_back')}
                    isNote
                    isRead
                    marks="ask"
                    busy={busy !== null}
                    errors={errors}
                    onClose={close}
                    onSend={(note, isPersonShown) =>
                        reply(
                            'sent_back',
                            note,
                            isPersonShown,
                            isPersonShown
                                ? saidAfterMark
                                : t('admin_videos.review.sent_back'),
                        )
                    }
                />
            ) : null}
        </VideoCard>
    );
}
