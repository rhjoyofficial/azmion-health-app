// AD-70, what viewers reported about videos (plan-WP-23 decision 23): one card for each video, serious ones first, and one answer for all
// its reports. Nobody reads who sent one.
import { Link } from '@inertiajs/react';
import { Flag } from 'lucide-react';
import { useState } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { Asking } from '@/kit/media/video-asking';
import { StaleVideo, VideoCard } from '@/kit/media/video-parts';
import { useVideoSend } from '@/kit/media/video-send';
import { WriteLine } from '@/kit/media/write-line';
import type {
    ReportedVideo,
    VideoReportsPageProps,
} from '@/types/admin-videos';
import {
    ReasonQuestion,
    StaffStateBadge,
    fullName,
    useSaidAfterMark,
} from './parts';

const LIST = '/admin/videos/reports';

export default function VideoReports({ videos }: VideoReportsPageProps) {
    const { t } = useI18n();
    const list = useAccountList<ReportedVideo>('videos', videos);

    return (
        <AdminPage
            title={t('video_reports.title')}
            description={t('video_reports.intro')}
        >
            <WriteLine hasTyping={false}>
                <StaleVideo />
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Flag}
                        title={t('video_reports.none')}
                        message={t('video_reports.none_hint')}
                    />
                ) : (
                    <ul
                        aria-label={t('video_reports.title')}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-6"
                    >
                        {list.rows.map((video) => (
                            <li key={video.href}>
                                <Reported video={video} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
            </WriteLine>
        </AdminPage>
    );
}

function Reported({ video }: { video: ReportedVideo }) {
    const { t } = useI18n();
    const format = useFormat();
    const { firstAt, notes, people, publisher, reasons } = video;

    return (
        <VideoCard title={video.title ?? t('admin_videos.same_film.no_title')}>
            <div className="flex flex-col items-start gap-4">
                <div className="flex flex-wrap items-center gap-3">
                    {video.isUrgent ? (
                        <Badge tone="danger">{t('video_reports.urgent')}</Badge>
                    ) : null}
                    <StaffStateBadge
                        state={video.state}
                        publisher={publisher}
                    />
                    <span className="text-body text-text-primary">
                        {publisher.kind === 'doctor'
                            ? fullName(publisher)
                            : t('admin_videos.company')}
                    </span>
                </div>
                {video.isOwn ? (
                    <p className="text-body text-text-secondary">
                        {t('video_reports.own')}
                    </p>
                ) : (
                    <>
                        <p className="text-body-strong text-text-primary">
                            {t('video_reports.people', { count: people ?? 0 })}
                            {firstAt === null
                                ? null
                                : ` · ${t('video_reports.since', { date: format.date(firstAt) })}`}
                        </p>
                        <ul className="flex flex-wrap gap-2">
                            {reasons.map(({ reason, count }) => (
                                <li key={reason}>
                                    <Badge tone="neutral">
                                        {`${t(`video_reports.reason.${reason}`)}: ${format.number(count)}`}
                                    </Badge>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
                {notes === null || notes.length === 0 ? null : (
                    <section className="flex w-full flex-col gap-2">
                        <h3 className="text-label text-text-primary">
                            {t('video_reports.notes')}
                        </h3>
                        <ul className="flex flex-col gap-3">
                            {notes.map((one, index) => (
                                <li
                                    key={`${one.at} ${index}`}
                                    className="border-s-2 border-border-default ps-3 text-body text-text-primary"
                                >
                                    <p className="break-words whitespace-pre-line">
                                        {one.note}
                                    </p>
                                    <p className="text-small text-text-secondary">
                                        {`${t(`video_reports.reason.${one.reason}`)} · ${format.date(one.at)}`}
                                    </p>
                                </li>
                            ))}
                        </ul>
                        {video.moreNotes === 0 ? null : (
                            <p className="text-small text-text-secondary">
                                {t('video_reports.more_notes', {
                                    count: video.moreNotes,
                                })}
                            </p>
                        )}
                    </section>
                )}
                <div className="flex flex-wrap gap-3">
                    <Button asChild variant="secondary">
                        <Link href={video.href}>
                            {t('video_reports.open_video')}
                        </Link>
                    </Button>
                    {video.answer === null ? null : (
                        <Answer
                            key={video.version}
                            video={video}
                            url={video.answer}
                        />
                    )}
                </div>
            </div>
        </VideoCard>
    );
}

/** One answer for all open reports of the video. */
function Answer({ video, url }: { video: ReportedVideo; url: string }) {
    const { t } = useI18n();
    const { send, busy, errors, setErrors } = useVideoSend();
    const saidAfterMark = useSaidAfterMark();
    const [isAsking, setAsking] = useState(false);
    const close = () => {
        setAsking(false);
        setErrors({});
    };

    return (
        <>
            {isAsking ? null : <OtherErrors errors={errors} fields={[]} />}
            <Asking
                button={t('video_reports.dismiss')}
                title={t('video_reports.dismiss_title')}
                description={t('video_reports.dismiss_text')}
                confirmLabel={t('video_reports.dismiss')}
                write={() => ({
                    withKey: true,
                    doneAt: LIST,
                    method: 'post',
                    url,
                    data: {
                        answer: 'dismissed',
                        reason: null,
                        person_shown: false,
                        version: video.version,
                    },
                    said: t('video_reports.dismissed'),
                })}
            />
            <Button onClick={() => setAsking(true)}>
                {t(
                    video.canComeOff
                        ? 'video_reports.take_off'
                        : 'video_reports.close',
                )}
            </Button>
            {isAsking ? (
                <ReasonQuestion
                    title={t(
                        video.canComeOff
                            ? 'video_reports.take_off_title'
                            : 'video_reports.close_title',
                    )}
                    description={t(
                        video.canComeOff
                            ? 'video_reports.take_off_text'
                            : 'video_reports.close_text',
                    )}
                    label={t('admin_videos.reason')}
                    confirmLabel={t(
                        video.canComeOff
                            ? 'video_reports.take_off'
                            : 'video_reports.close',
                    )}
                    isRead={video.publisher.kind === 'doctor'}
                    marks={video.canMarkPerson ? 'ask' : 'never'}
                    busy={busy !== null}
                    errors={errors}
                    onClose={close}
                    onSend={(reason, isPersonShown) =>
                        send(
                            {
                                withKey: true,
                                doneAt: LIST,
                                method: 'post',
                                url,
                                data: {
                                    answer: 'actioned',
                                    reason,
                                    person_shown: isPersonShown,
                                    version: video.version,
                                },
                                said: isPersonShown
                                    ? saidAfterMark
                                    : t(
                                          video.canComeOff
                                              ? 'admin_videos.unpublished'
                                              : 'video_reports.closed',
                                      ),
                            },
                            { onDone: close, onStale: close },
                        )
                    }
                />
            ) : null}
        </>
    );
}
