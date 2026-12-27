// The film of a video on the pages of doctors and staff (plan-WP-23 decisions 1 to 7, 26 and 31): choose it, wait for it, read why it
// failed, take another one. The upload itself is film-upload.tsx.
//
// The page does not ask by itself how far the work is: "Look again" does. So nobody stays signed in because a page was left open.
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    FilmLimits,
    FilmStatus,
    FilmUploadUrls,
} from '@/types/console-videos';
import { FilmUpload } from './film-upload';
import type { FilmUploadProps } from './film-upload';
import { clockText } from './media-text';
import { Asking } from './video-asking';
import { VideoCard } from './video-parts';
import { useLine } from './write-line';

export function FilmCard({
    film,
    failedBecause = film.failedBecause,
    limits,
    version,
    upload,
    promises,
    anotherUrl,
    onNextFilm,
    onPromisesNeeded,
    onSending,
    children,
}: {
    film: FilmStatus;
    /** The reason as this reader gets it. */
    failedBecause?: string | null;
    limits: FilmLimits;
    version: string;
    /** Null: no film can be chosen now. */
    upload: FilmUploadUrls | null;
    promises?: FilmUploadProps['promises'];
    anotherUrl: string | null;
    /** The film of this page has gone its way, whole or thrown away: what was ticked was about that one. */
    onNextFilm?: () => void;
    /** The server takes the film only with new promises. The page is loaded again by itself, with the words of today. */
    onPromisesNeeded?: () => void;
    onSending?: FilmUploadProps['onSending'];
    /** Above the upload field: what has to be said or ticked first. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const line = useLine();
    // Another film is another field: it stops what is on its way and forgets how much was there.
    const [round, setRound] = useState(0);
    const [seen, setSeen] = useState(film.state);
    const [isKnown, setKnown] = useState(false);

    // An upload that ended elsewhere: the field may not go on as if it were open. When the field said it itself, it stays, with
    // its words.
    if (seen !== film.state) {
        setSeen(film.state);
        setKnown(false);

        if (
            !isKnown &&
            seen === 'uploading' &&
            (film.state === 'none' || film.state === 'failed')
        ) {
            setRound((now) => now + 1);
        }
    }

    const isOnItsWay = film.state === 'waiting' || film.state === 'preparing';

    return (
        <VideoCard title={t('videos_common.form.film')}>
            <FilmWords
                film={film}
                failedBecause={failedBecause}
                hasField={upload !== null}
            />
            {upload === null ? null : (
                <>
                    {children}
                    <FilmUpload
                        key={round}
                        upload={upload}
                        limits={limits}
                        film={film}
                        promises={promises}
                        onSending={onSending}
                        onOtherFilm={() => line.refresh()}
                        onStopped={() => {
                            onNextFilm?.();

                            // The page was opened with this upload under way.
                            if (film.state === 'uploading') {
                                setKnown(true);
                                line.refresh();
                            }
                        }}
                        inTurn={(work) => line.inTurn(work)}
                        onPromisesNeeded={() => {
                            setKnown(true);
                            onPromisesNeeded?.();
                            line.refresh();
                        }}
                        onWhole={() => {
                            onNextFilm?.();
                            line.refresh();
                        }}
                    />
                </>
            )}
            {isOnItsWay || anotherUrl !== null ? (
                <div className="flex flex-wrap gap-3">
                    {isOnItsWay ? (
                        <Button
                            variant="secondary"
                            icon={RefreshCw}
                            onClick={() => line.refresh()}
                        >
                            {t('videos_common.form.look_again')}
                        </Button>
                    ) : null}
                    {anotherUrl === null ? null : (
                        <Asking
                            button={t('videos_common.form.another')}
                            title={t('videos_common.form.another_title')}
                            description={t('videos_common.form.another_text')}
                            confirmLabel={t(
                                'videos_common.form.another_confirm',
                            )}
                            onPress={() => {
                                setRound((now) => now + 1);
                                onNextFilm?.();
                            }}
                            write={() => ({
                                method: 'post',
                                url: anotherUrl,
                                data: { version },
                            })}
                        />
                    )}
                </div>
            ) : null}
        </VideoCard>
    );
}

/** Where the film stands, in words. */
function FilmWords({
    film,
    failedBecause,
    hasField,
}: {
    film: FilmStatus;
    failedBecause: string | null;
    /** The upload field stands below. It knows more than this page: it may have begun to send a film since the page was opened. */
    hasField: boolean;
}) {
    const { t, digits } = useI18n();
    const { number } = useFormat();

    switch (film.state) {
        case 'none':
        case 'uploading':
            return hasField ? null : (
                <p className="text-body text-text-secondary">
                    {t(`videos_common.form.film_${film.state}`)}
                </p>
            );
        case 'waiting':
        case 'preparing':
            return (
                <Alert
                    tone={film.isSlow ? 'warning' : 'info'}
                    title={
                        film.state === 'preparing'
                            ? t('videos_common.form.film_preparing')
                            : film.placeInQueue === null
                              ? t('videos_common.form.film_waiting')
                              : t('videos_common.form.film_place', {
                                    place: number(film.placeInQueue),
                                })
                    }
                >
                    {film.isSlow ? (
                        <p>{t('videos_common.form.film_slow')}</p>
                    ) : null}
                    <p>{t('videos_common.form.film_leave')}</p>
                </Alert>
            );
        case 'failed':
            return failedBecause === null ? null : (
                <Alert tone="danger" title={failedBecause} />
            );
        case 'there':
            return film.seconds === null ? null : (
                <p className="text-body text-text-primary">
                    {t('videos_common.form.film_there', {
                        time: clockText(film.seconds, digits),
                    })}
                </p>
            );
        case 'gone':
            return film.goneBecause === null ? null : (
                <p className="text-body text-text-primary">
                    {film.goneBecause}
                </p>
            );
    }
}
