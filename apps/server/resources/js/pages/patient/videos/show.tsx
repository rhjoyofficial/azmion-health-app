// WB-33, one health video of a signed-in patient (plan-WP-23 decisions 19 to 23): the player, whose it is, the text, the way to book its
// doctor, and "report this video". Every press on play asks the server again, so a video that is gone in between says so.
import { Head, Link } from '@inertiajs/react';
import { Flag, Stethoscope } from 'lucide-react';
import { useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { PlayRefused, VideoPlayer } from '@/kit/media/video-player';
import type { VideoQuality } from '@/kit/media/video-player';
import { VideoPublisher } from '@/site/video-card';
import { VideoMore } from '@/site/video-more';
import type {
    PatientVideoPageProps,
    PatientVideoPlay,
} from '@/types/patient-videos';
import { ReportVideo } from './report-video';

const sent = (quality: VideoQuality) => ({
    quality: quality === 'lowData' ? 'low_data' : 'standard',
});

async function ask(
    url: string,
    quality: VideoQuality,
): Promise<PatientVideoPlay> {
    const answer = await requestJson<PatientVideoPlay>(url, {
        body: sent(quality),
    });

    if (answer.ok) {
        return answer.data;
    }

    throw new PlayRefused(answer.status);
}

export default function PatientVideo(page: PatientVideoPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const [isReporting, setReporting] = useState(false);
    const { bookHref, captionsUrl, healthNote, publisher, report, topic } =
        page;

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('nav.patient.videos')}
            activeKey="videos"
            actingFor={null}
        >
            <Head title={page.title} />
            <div className="mx-auto grid w-full max-w-6xl min-w-0 items-start gap-8 xl:grid-cols-[minmax(0,1fr)_22rem]">
                <article className="flex min-w-0 flex-col gap-5">
                    <VideoPlayer
                        // Another video is another player: nothing of the one before may go on.
                        key={page.play}
                        title={page.title}
                        seconds={page.seconds}
                        poster={page.picture?.url ?? null}
                        bytes={page.bytes}
                        captions={
                            captionsUrl === null
                                ? undefined
                                : { src: captionsUrl, language: page.language }
                        }
                        onAsk={(quality) => ask(page.play, quality)}
                        // A number and nothing else: when it does not arrive, nobody misses it.
                        onWatched={(quality) =>
                            void requestJson(page.complete, {
                                body: sent(quality),
                            })
                        }
                        allHref={page.listHref}
                    />
                    <header className="flex flex-col gap-2">
                        <h2 className="text-h1 break-words text-text-primary">
                            {page.title}
                        </h2>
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
                            <time dateTime={page.publishedOn}>
                                {format.date(page.publishedOn)}
                            </time>
                        </p>
                    </header>
                    {healthNote === '' ? null : (
                        <Alert tone="info" title={healthNote} />
                    )}
                    {page.description === null ? null : (
                        <p className="max-w-prose text-body break-words whitespace-pre-line text-text-primary">
                            {page.description}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-3">
                        {bookHref === null ? null : (
                            <Button asChild icon={Stethoscope}>
                                <Link href={bookHref}>{t('videos.book')}</Link>
                            </Button>
                        )}
                        {report === null ? null : (
                            <Button
                                variant="secondary"
                                icon={Flag}
                                onClick={() => setReporting(true)}
                            >
                                {t('videos.report')}
                            </Button>
                        )}
                    </div>
                </article>
                <VideoMore videos={page.more} listHref={page.listHref} />
            </div>
            {isReporting && report !== null ? (
                <ReportVideo
                    report={report}
                    onClose={() => setReporting(false)}
                />
            ) : null}
        </AuthWorkArea>
    );
}
