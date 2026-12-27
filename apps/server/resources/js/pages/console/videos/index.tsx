// DC-33, the doctor's own videos (plan-WP-23, 23a): where each one stands, and "New video". What was changed last comes first; the
// server pages the list, and nothing is searched here: a title never goes into an address.
import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { useName } from '@/kit/doctors/own-parts';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import {
    VIDEO_STATES,
    VideoFacts,
    VideoStateBadge,
    VideoThumb,
    VideoViews,
} from '@/kit/media/video-parts';
import { NewVideoSheet } from '@/kit/media/video-text-form';
import type {
    MyVideoRow,
    MyVideosPageProps,
    NewVideoForm,
} from '@/types/console-videos';

export default function MyVideos({
    videos,
    isSuspended,
    create,
    unfinished,
}: MyVideosPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useName();
    // The form keeps the door it was opened with: the limit can be reached in another tab meanwhile, and then the refusal stands in
    // the form, beside what was typed.
    const [making, setMaking] = useState<NewVideoForm | null>(null);
    const title = t('console_videos.title');
    const makeNew = create ? (
        <Button icon={Plus} onClick={() => setMaking(create)}>
            {t('console_videos.new')}
        </Button>
    ) : null;

    const columns: Column<MyVideoRow>[] = [
        {
            key: 'video',
            header: t('console_videos.column.video'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 items-start gap-3">
                    <VideoThumb coverUrl={row.coverUrl} />
                    <span className="flex min-w-0 flex-col gap-0.5">
                        <Link
                            href={row.href}
                            className="inline-flex min-h-touch items-center text-body-strong break-words text-text-link underline-offset-4 hover:underline"
                        >
                            {row.title}
                        </Link>
                        <VideoFacts
                            topic={nameOf(row.topic)}
                            language={row.language}
                            seconds={row.seconds}
                        />
                    </span>
                </span>
            ),
        },
        {
            key: 'state',
            header: t('console_videos.column.state'),
            priority: 2,
            cell: (row) => <VideoStateBadge state={row.state} />,
        },
        {
            key: 'views',
            header: t('console_videos.column.views'),
            align: 'end',
            priority: 3,
            cell: (row) => <VideoViews views={row.views} />,
            isEmpty: (row) => row.views === null,
        },
        {
            key: 'changed',
            header: t('console_videos.column.changed'),
            priority: 4,
            cell: (row) => format.date(row.changedAt),
        },
    ];

    return (
        <AuthWorkArea surface="console" title={title} activeKey="videos">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-5">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex max-w-3xl min-w-0 flex-1 basis-72 flex-col gap-1 text-body text-text-secondary">
                        <p>{t('console_videos.intro')}</p>
                        {create ? (
                            <p>
                                {t('console_videos.unfinished', {
                                    now: format.number(unfinished.now),
                                    max: format.number(unfinished.max),
                                })}
                            </p>
                        ) : null}
                    </div>
                    {makeNew}
                </div>
                {isSuspended ? (
                    <Alert
                        tone="warning"
                        title={t('videos_common.problem.doctor_suspended')}
                    />
                ) : create ? null : (
                    <Alert
                        tone="info"
                        title={t('videos_common.problem.too_many_unfinished')}
                    />
                )}
                <DataTable
                    prop="videos"
                    data={videos}
                    columns={columns}
                    caption={title}
                    captionHidden
                    getRowId={(row) => row.href}
                    filters={[
                        {
                            kind: 'select',
                            name: 'state',
                            label: t('console_videos.column.state'),
                            options: VIDEO_STATES.map((state) => ({
                                value: state,
                                label: t(`videos_common.state.${state}`),
                            })),
                        },
                    ]}
                    empty={{
                        title: t('console_videos.empty.title'),
                        // Nobody is asked to film while no video can be made.
                        message:
                            create === null
                                ? undefined
                                : t('console_videos.empty.message'),
                    }}
                />
            </div>
            {making ? (
                <NewVideoSheet
                    create={making}
                    title={t('console_videos.new')}
                    description={t('console_videos.new_text')}
                    onClose={() => setMaking(null)}
                />
            ) : null}
        </AuthWorkArea>
    );
}
