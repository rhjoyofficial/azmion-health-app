// The recording of a call: one film for each person, side by side, with one button (plan-WP-16 decisions 30 to 35). It is put together when
// somebody asks, so the first press may take a while. There is no download, and for staff the name of the viewer stands across the picture.
import { Pause, Play } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { useStepUp } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    CopyState,
    Film,
    PlayAnswer,
    RecordingStepUp,
} from '@/types/recording-pages';
import { clockOf, isOff, leaderAt, lengthOf, placeIn } from './timeline';

const ASK_AGAIN_MS = 5_000;
const LOOK_MS = 200;

type Asking = { copy: CopyState; films: Film[]; problem: string | null };

export function RecordedCall({
    play,
    close,
    copy,
    stepUp,
    body,
    viewer = null,
}: {
    play: string;
    close: string;
    copy: CopyState;
    stepUp: RecordingStepUp;
    /** What staff have to say: the case and the reason. */
    body?: Record<string, unknown>;
    /** Written across the picture; null for the patient and the doctor. */
    viewer?: string | null;
}) {
    const { t } = useI18n();
    const [asking, setAsking] = useState<Asking>({
        copy,
        films: [],
        problem: null,
    });
    const [isBusy, setIsBusy] = useState(false);
    const [isAsked, setIsAsked] = useState(false);
    const { confirmFirst, dialog } = useStepUp({
        stepUpUrl: stepUp.url,
        method: stepUp.method,
        stepUpMinutes: stepUp.minutes,
    });

    const ask = useCallback(async () => {
        const press = async (): Promise<void> => {
            setIsBusy(true);
            const answer = await requestJson<PlayAnswer>(play, { body });
            setIsBusy(false);

            if (answer.ok) {
                setIsAsked(true);
                setAsking({ ...answer.data, problem: null });

                return;
            }
            if (answer.code === 'step_up_required') {
                confirmFirst(() => void press());

                return;
            }
            setIsAsked(false);
            setAsking((old) => ({
                ...old,
                problem:
                    Object.values(answer.errors)[0] ??
                    answer.message ??
                    t('recording.not_loaded'),
            }));
        };
        await press();
    }, [play, body, confirmFirst, t]);

    // The copy is being made: the same press again until it is there.
    useEffect(() => {
        if (!isAsked || asking.copy !== 'making') {
            return;
        }
        const timer = setTimeout(() => void ask(), ASK_AGAIN_MS);

        return () => clearTimeout(timer);
    }, [isAsked, asking, ask]);

    // The end of the viewing. A page that dies says nothing; five minutes of silence end it then.
    const hasFilms = asking.films.length > 0;
    useEffect(
        () =>
            hasFilms
                ? () => {
                      void requestJson(close, { body: {} });
                  }
                : undefined,
        [hasFilms, close],
    );

    const lost = useCallback(
        () =>
            setAsking({
                copy: 'ready',
                films: [],
                problem: t('recording.stopped'),
            }),
        [t],
    );

    return (
        <div className="flex min-w-0 flex-col gap-4">
            {asking.problem === null ? null : (
                <Alert tone="warning" title={asking.problem} />
            )}
            {asking.copy === 'failed' && isAsked ? (
                <Alert tone="warning" title={t('recording.failed')} />
            ) : null}
            {hasFilms ? (
                <Films films={asking.films} viewer={viewer} onLost={lost} />
            ) : isAsked && asking.copy === 'making' ? (
                <p role="status" className="text-body text-text-secondary">
                    {t('recording.making')}
                </p>
            ) : (
                <Button
                    onClick={() => void ask()}
                    loading={isBusy}
                    className="self-start"
                >
                    {t('recording.watch')}
                </Button>
            )}
            {dialog}
        </div>
    );
}

function Films({
    films: given,
    viewer,
    onLost,
}: {
    films: Film[];
    viewer: string | null;
    onLost: () => void;
}) {
    const { t } = useI18n();
    const films = useMemo(
        () =>
            [...given].sort(
                (a, b) =>
                    Number(b.role === 'doctor') - Number(a.role === 'doctor') ||
                    a.offsetMs - b.offsetMs,
            ),
        [given],
    );
    const players = useRef<(HTMLVideoElement | null)[]>([]);
    const clock = useRef({ at: 0, seen: 0 });
    const [at, setAt] = useState(0);
    const [isPlaying, setIsPlaying] = useState(false);
    const length = lengthOf(films);

    const follow = useCallback(
        (runs: boolean, lead: number) => {
            films.forEach((film, i) => {
                const player = players.current[i];
                const place = placeIn(film, clock.current.at);

                if (!player) {
                    return;
                }
                if (
                    place !== null &&
                    i !== lead &&
                    isOff(player.currentTime * 1000, place)
                ) {
                    player.currentTime = place / 1000;
                }
                if (runs && place !== null) {
                    if (player.paused) {
                        // A browser that does not play now is asked again at the next look.
                        player.play().catch(() => undefined);
                    }
                } else if (!player.paused) {
                    player.pause();
                }
            });
        },
        [films],
    );

    useEffect(() => {
        if (!isPlaying) {
            follow(false, -1);

            return;
        }
        clock.current.seen = performance.now();
        const timer = setInterval(() => {
            const now = performance.now();
            const lead = leaderAt(films, clock.current.at);
            const player = lead === -1 ? null : players.current[lead];
            const place = player ? player.currentTime * 1000 : null;

            // Just begun, or just moved: the leader is set to the clock once, from then on the clock follows it.
            if (player && place !== null && !player.paused) {
                clock.current.at = films[lead].offsetMs + place;
                // The very end of a film may lie some milliseconds before its length.
                if (player.ended) {
                    clock.current.at =
                        films[lead].offsetMs + films[lead].durationMs;
                }
            } else if (player && place !== null) {
                const should = clock.current.at - films[lead].offsetMs;

                if (isOff(place, should)) {
                    player.currentTime = should / 1000;
                }
                if (player.ended) {
                    clock.current.at =
                        films[lead].offsetMs + films[lead].durationMs;
                }
            } else {
                clock.current.at += now - clock.current.seen;
            }
            clock.current.seen = now;

            if (clock.current.at >= length) {
                clock.current.at = length;
                setIsPlaying(false);
            }
            follow(clock.current.at < length, lead);
            setAt(clock.current.at);
        }, LOOK_MS);

        return () => clearInterval(timer);
    }, [isPlaying, films, follow, length]);

    const goTo = (next: number) => {
        clock.current.at = next;
        setAt(next);
        films.forEach((film, i) => {
            const player = players.current[i];
            const place = placeIn(film, next);

            if (player && place !== null) {
                player.currentTime = place / 1000;
            }
        });
    };

    const press = () => {
        if (!isPlaying && at >= length) {
            goTo(0);
        }
        setIsPlaying(!isPlaying);
    };

    return (
        <section aria-label={t('recording.films')} className="min-w-0">
            <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                {films.map((film, i) => (
                    <figure
                        key={film.url}
                        className={
                            placeIn(film, at) === null
                                ? 'min-w-0 opacity-40'
                                : 'min-w-0'
                        }
                    >
                        <div className="relative overflow-hidden rounded-lg bg-surface-inverse-deep">
                            {/* oxlint-disable-next-line jsx-a11y/media-has-caption -- a call between two people has no written words beside it */}
                            <video
                                ref={(element) => {
                                    players.current[i] = element;
                                }}
                                src={film.url}
                                preload="metadata"
                                playsInline
                                disablePictureInPicture
                                onError={onLost}
                                onContextMenu={(event) =>
                                    event.preventDefault()
                                }
                                className="aspect-video w-full object-contain"
                            />
                            {viewer === null ? null : (
                                <span
                                    aria-hidden="true"
                                    className="pointer-events-none absolute inset-0 flex items-center justify-center text-center text-body text-text-on-inverse-muted opacity-60"
                                >
                                    {viewer}
                                </span>
                            )}
                        </div>
                        <figcaption className="mt-1 text-small text-text-secondary">
                            {t(`recording.role.${film.role}`)}
                        </figcaption>
                    </figure>
                ))}
            </div>
            <div className="mt-3 flex min-w-0 items-center gap-3">
                <Button
                    variant="secondary"
                    icon={isPlaying ? Pause : Play}
                    onClick={press}
                >
                    {t(isPlaying ? 'recording.pause' : 'recording.play')}
                </Button>
                <input
                    type="range"
                    min={0}
                    max={length}
                    step={1000}
                    value={at}
                    aria-label={t('recording.place')}
                    aria-valuetext={clockOf(at)}
                    onChange={(event) => goTo(Number(event.target.value))}
                    className="min-w-0 flex-1 accent-primary"
                />
                <span className="text-small whitespace-nowrap text-text-secondary tabular-nums">
                    {clockOf(at)} / {clockOf(length)}
                </span>
            </div>
        </section>
    );
}
