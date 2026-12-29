// AD-67, the library of the health videos (plan-WP-23, 23a): every video of doctors and of the company, what waits for approval and
// what hangs. Of a video a doctor has not sent, staff see that it is there and no more (decision 32): the title is null.
import { Link } from '@inertiajs/react';
import { Plus, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { useName } from '@/kit/doctors/own-parts';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import {
    VIDEO_STATES,
    VideoFacts,
    VideoThumb,
    VideoViews,
} from '@/kit/media/video-parts';
import { NewVideoSheet } from '@/kit/media/video-text-form';
import type { LibraryRow, VideoLibraryPageProps } from '@/types/admin-videos';
import type { NewVideoForm } from '@/types/console-videos';
import { StaffStateBadge, fullName } from './parts';

export default function VideoLibrary({
    videos,
    topics,
    create,
    unfinished,
    review,
    topicsHref,
}: VideoLibraryPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const nameOf = useName();
    // The form keeps the door it was opened with: the limit can be reached in another tab meanwhile, and then the refusal stands in
    // the form, beside what was typed.
    const [making, setMaking] = useState<NewVideoForm | null>(null);
    const title = t('admin_videos.title');

    const columns: Column<LibraryRow>[] = [
        {
            key: 'video',
            header: t('admin_videos.column.video'),
            priority: 1,
            cell: (row) => (
                <span className="flex min-w-0 items-start gap-3">
                    <VideoThumb coverUrl={row.coverUrl} />
                    <span className="flex min-w-0 flex-col gap-0.5">
                        <Link
                            href={row.href}
                            className="inline-flex min-h-touch items-center text-body-strong break-words text-text-link underline-offset-4 hover:underline"
                        >
                            {row.title ?? (
                                <>
                                    {t('admin_videos.state.draft')}
                                    {/* Many rows say the same: the name of the link says whose it is. */}
                                    <span className="sr-only">
                                        {row.publisher.kind === 'doctor'
                                            ? `, ${fullName(row.publisher)}`
                                            : ''}
                                    </span>
                                </>
                            )}
                        </Link>
                        <VideoFacts
                            topic={
                                row.topic === null ? null : nameOf(row.topic)
                            }
                            language={row.language}
                            seconds={row.seconds}
                        />
                    </span>
                </span>
            ),
        },
        {
            key: 'publisher',
            header: t('admin_videos.column.publisher'),
            priority: 2,
            cell: ({ publisher }) =>
                publisher.kind === 'company' ? (
                    t('admin_videos.company')
                ) : (
                    <span className="flex flex-col items-start gap-0.5">
                        <span>{fullName(publisher)}</span>
                        <span className="text-small font-normal text-text-secondary">
                            {t('admin_videos.bmdc', {
                                number: publisher.bmdcNumber,
                            })}
                        </span>
                        {publisher.isListed ? null : (
                            <Badge tone="warning" icon={TriangleAlert}>
                                {t('admin_videos.not_listed_short')}
                            </Badge>
                        )}
                    </span>
                ),
        },
        {
            key: 'state',
            header: t('admin_videos.column.state'),
            priority: 3,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    <StaffStateBadge
                        state={row.state}
                        publisher={row.publisher}
                    />
                    {row.stuck === null ? null : (
                        <Badge tone="danger" icon={TriangleAlert}>
                            {t('admin_videos.stuck', {
                                minutes: format.number(row.stuck.minutes),
                            })}
                        </Badge>
                    )}
                    {row.waitsForStaff ? (
                        <Badge tone="danger" icon={TriangleAlert}>
                            {t('admin_videos.our_side')}
                        </Badge>
                    ) : null}
                    {row.isPublic ? (
                        <span className="text-small text-text-secondary">
                            {t('admin_videos.website_yes')}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'views',
            header: t('admin_videos.column.views'),
            align: 'end',
            priority: 5,
            cell: (row) => <VideoViews views={row.views} />,
            isEmpty: (row) => row.views === null,
        },
        {
            key: 'created',
            header: t('admin_videos.column.created'),
            priority: 4,
            cell: (row) => format.date(row.createdAt),
        },
    ];

    return (
        <AdminPage
            title={title}
            description={t('admin_videos.intro')}
            actions={
                topicsHref === null && create === null ? undefined : (
                    <>
                        {topicsHref === null ? null : (
                            <Button variant="secondary" asChild>
                                <Link href={topicsHref}>
                                    {t('admin_videos.topics')}
                                </Link>
                            </Button>
                        )}
                        {create === null ? null : (
                            <Button
                                icon={Plus}
                                onClick={() => setMaking(create)}
                            >
                                {t('admin_videos.new')}
                            </Button>
                        )}
                    </>
                )
            }
        >
            {unfinished !== null && unfinished.now >= unfinished.max ? (
                <Alert
                    tone="info"
                    title={t('admin_videos.unfinished_full', {
                        max: format.number(unfinished.max),
                    })}
                />
            ) : null}
            {review === null ? null : (
                <AdminCard
                    title={t('admin_videos.waiting')}
                    actions={
                        <Button
                            variant={
                                review.waiting === 0 ? 'secondary' : 'primary'
                            }
                            asChild
                        >
                            <Link href={review.href}>
                                {t('admin_videos.waiting_open')}
                            </Link>
                        </Button>
                    }
                >
                    <p className="text-body text-text-primary">
                        {[
                            review.waiting === 0
                                ? t('admin_videos.waiting_none')
                                : t('admin_videos.waiting_count', {
                                      count: review.waiting,
                                  }),
                            review.oldestAt === null
                                ? ''
                                : t('admin_videos.waiting_since', {
                                      date: format.date(review.oldestAt),
                                  }),
                        ]
                            .join(' ')
                            .trim()}
                    </p>
                </AdminCard>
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
                        label: t('admin_videos.column.state'),
                        options: VIDEO_STATES.map((state) => ({
                            value: state,
                            // One choice finds the videos of doctors and of the company, so two of them need more words.
                            label: t(
                                state === 'draft'
                                    ? 'admin_videos.filter.draft'
                                    : state === 'ready'
                                      ? 'admin_videos.filter.ready'
                                      : `admin_videos.state.${state}`,
                            ),
                        })),
                    },
                    {
                        kind: 'select',
                        name: 'publisher',
                        label: t('admin_videos.filter.publisher'),
                        options: [
                            {
                                value: 'doctor',
                                label: t('admin_videos.publisher.doctor'),
                            },
                            {
                                value: 'company',
                                label: t('admin_videos.publisher.company'),
                            },
                        ],
                    },
                    {
                        kind: 'select',
                        name: 'topic',
                        label: t('admin_videos.filter.topic'),
                        options: topics.map(({ id, name, isActive }) => ({
                            value: id,
                            label: isActive
                                ? nameOf(name)
                                : t('admin_videos.filter.topic_off', {
                                      name: nameOf(name),
                                  }),
                        })),
                    },
                ]}
                empty={{
                    title: t('admin_videos.empty.title'),
                    message: t('admin_videos.empty.message'),
                }}
            />
            {making ? (
                <NewVideoSheet
                    create={making}
                    title={t('admin_videos.new')}
                    description={t('admin_videos.new_text')}
                    onClose={() => setMaking(null)}
                />
            ) : null}
        </AdminPage>
    );
}
