// The field that brings the film of a health video (plan-WP-23 decisions 1 to 4), for doctors and staff. It draws the card of
// FileUpload; send-film.ts sends the pieces.
//
// A browser cannot open the film again by itself after the page was closed: the field says how much is there and asks for the same
// film again. The name of the file stands on the card only, and goes nowhere.
//
// "Cancel" throws the film away, also on the server: it is the wrong one. Whoever wants to go on later closes the page. When a part has
// arrived a question comes first. The page may not know of it, when another tab is sending the same film: then the server throws
// nothing away and says how much is there, and the question comes after the press.
import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FileUploadView } from '@/kit/forms/file-upload';
import type { FileUploadState } from '@/kit/forms/file-upload';
import { formatBytes } from '@/kit/forms/parse';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    FilmLimits,
    FilmStatus,
    FilmUploadUrls,
} from '@/types/console-videos';
import { FilmStopped, filmExtension, sendFilm, stopFilm } from './send-film';
import type {
    FilmPromises,
    FilmStep,
    FilmThere,
    OtherVideo,
    SendFilmOptions,
} from './send-film';
import { SignedOutNote } from './signed-out';

/** A promise belongs to one upload: after these answers of the server a company film needs the ticks again. */
const ASKS_AGAIN = [
    'upload_ended',
    'upload_stopped',
    'upload_of_somebody_else',
    'promises_missing',
    'wording_changed',
];

/** After these nothing of the film is on the server any more: it looked at the first piece and threw it away, or the upload is over. */
const LEAVES_NOTHING = [
    'upload_ended',
    'upload_stopped',
    'not_a_film',
    'kind_not_taken',
];

const ACCEPT = ['video/mp4', 'video/quicktime', '.mp4', '.mov'];

export type FilmUploadProps = {
    upload: FilmUploadUrls;
    limits: FilmLimits;
    film: FilmStatus;
    /** A company film: the three promises come before the first byte. */
    promises?: FilmPromises;
    /** Only with `promises`: the server wants them anew. Empty the ticks and load the page again, for the words of today. */
    onPromisesNeeded?: () => void;
    /** True while a film is on its way, and until the page knows of the whole one. */
    onSending?: (isSending: boolean) => void;
    /** The server has the whole film: visit the page again. */
    onWhole: () => void;
    /** The film was thrown away by hand, and the server knows it. */
    onStopped?: () => void;
    /** A film has begun that is not the chosen one: load the page again, it has the button that throws that one away. */
    onOtherFilm?: () => void;
    /** Hands the whole film over between two writes of the page: it makes the page old as well. */
    inTurn?: SendFilmOptions['inTurn'];
};

type Shown =
    | { kind: 'idle' }
    | { kind: 'running'; file: File; step: FilmStep }
    | { kind: 'whole'; file: File }
    | {
          kind: 'stopped';
          file: File;
          message: string;
          canRetry: boolean;
          isSignedOut?: boolean;
          /** The video whose film is on its way instead. */
          running?: OtherVideo;
      };

type Question =
    /** "Cancel" was pressed and a part is there. The film goes on meanwhile. */
    | { kind: 'stop' }
    /** It was stopped here, but the server has more than this page knew. `isNext`: this film was chosen since, and waits. */
    | { kind: 'more'; file: File; isNext: boolean };

export function FilmUpload({
    upload,
    limits,
    film,
    promises,
    onPromisesNeeded,
    onSending,
    onWhole,
    onStopped,
    onOtherFilm,
    inTurn,
}: FilmUploadProps) {
    const { t, digits } = useI18n();
    const { dateTime, number } = useFormat();
    const [shown, setNow] = useState<Shown>({ kind: 'idle' });
    // What this page knows is newer than what it was opened with.
    const [there, setThere] = useState<FilmThere | null>(film.uploaded);
    const [asksAgain, setAsksAgain] = useState(false);
    const [question, ask] = useState<Question | null>(null);
    const running = useRef<AbortController | null>(null);
    /** What was sent before, until its last call is over: the next film waits for it. */
    const before = useRef<Promise<unknown>>(Promise.resolve());
    /** What the page believed to be there at a stop the server has not heard of yet. */
    const stopOwed = useRef<number | null>(null);
    const isHere = useRef(true);
    const isRunning = shown.kind === 'running';
    const { box, keepFocus } = useKeptFocus(shown.kind);

    const setShown = (next: Shown, isFromDialog = false) => {
        keepFocus(isFromDialog);
        setNow(next);
    };

    const isSending = isRunning || shown.kind === 'whole';

    useEffect(() => {
        onSending?.(isSending);

        return () => onSending?.(false);
    }, [isSending, onSending]);
    useEffect(() => {
        isHere.current = true;

        return () => {
            isHere.current = false;
            running.current?.abort();
        };
    }, []);
    useKeepOpen(isRunning);

    /** The words that name a limit get it; the others have no place for it. */
    const problem = (code: string) =>
        t(`videos_common.problem.${code}`, { mb: number(limits.maxMb) });

    const words = (stop: FilmStopped): string => {
        // Nobody chose that film here before.
        if (stop.code === 'other_film' && film.uploaded?.isOwn === false) {
            return t('videos_common.upload.colleague');
        }
        const own: Record<string, string> = {
            signed_out: t('videos_common.upload.signed_out'),
            server: t('videos_common.problem.storage_low'),
            unreadable: t('videos_common.fail.damaged'),
        };

        return stop.words ?? own[stop.code] ?? problem(stop.code);
    };

    const start = async (file: File) => {
        const refuse = (code: string) =>
            setShown({
                kind: 'stopped',
                file,
                message: problem(code),
                canRetry: false,
            });
        const extension = filmExtension(file);

        if (extension === '3gp') {
            return refuse('kind_not_taken');
        }

        if (extension === null || file.size === 0) {
            return refuse('not_a_film');
        }

        if (file.size > limits.maxMb * 1024 * 1024) {
            return refuse('video_too_large');
        }

        running.current?.abort();
        const controller = new AbortController();
        running.current = controller;
        ask(null);
        setShown({ kind: 'running', file, step: { kind: 'checking' } });
        const work = before.current.then(() =>
            sendFilm(file, {
                urls: upload,
                extension,
                promises,
                signal: controller.signal,
                onStep: (step) => setShown({ kind: 'running', file, step }),
                onThere: setThere,
                stopFirst: stopOwed.current,
                onStopHeard: () => {
                    stopOwed.current = null;
                },
                inTurn,
            }),
        );
        before.current = work.catch(() => undefined);

        try {
            await work;
            setAsksAgain(false);
            setShown({ kind: 'whole', file });
            onWhole();
        } catch (error) {
            // Stopped by hand, or the page is gone.
            if (controller.signal.aborted) {
                return;
            }
            const stop =
                error instanceof FilmStopped
                    ? error
                    : new FilmStopped('server', null, true);

            if (stop.facts.there !== undefined) {
                setThere(stop.facts.there);
                setShown({ kind: 'idle' });
                ask({ kind: 'more', file, isNext: true });

                return;
            }

            if (LEAVES_NOTHING.includes(stop.code)) {
                setThere(null);
            }
            const isForPromises =
                promises !== undefined && ASKS_AGAIN.includes(stop.code);
            setShown({
                kind: 'stopped',
                file,
                message: words(stop),
                canRetry: stop.canRetry || isForPromises,
                isSignedOut: stop.code === 'signed_out',
                running: stop.facts.running,
            });

            if (isForPromises) {
                setAsksAgain(true);
                onPromisesNeeded?.();
            }

            if (stop.code === 'other_film') {
                onOtherFilm?.();
            }
        }
    };

    const throwAway = (file: File, believed: number) => {
        const thrown = running.current;
        thrown?.abort();
        stopOwed.current = believed;
        ask(null);
        setThere(null);
        setShown({ kind: 'idle' }, true);
        before.current = before.current.then(async () => {
            const end = await stopFilm(upload, believed);
            const isNextChosen = running.current !== thrown;

            // Told again before the next film, which then asks the question.
            if (
                end.kind === 'unheard' ||
                (end.kind === 'more' && isNextChosen)
            ) {
                return;
            }
            stopOwed.current = null;

            if (!isHere.current) {
                return;
            }

            switch (end.kind) {
                case 'whole':
                    return onWhole();
                case 'stopped':
                    return onStopped?.();
                case 'more':
                    setThere(end.there);

                    return ask({ kind: 'more', file, isNext: false });
                case 'colleague':
                    if (!isNextChosen) {
                        setShown({
                            kind: 'stopped',
                            file,
                            message: t('videos_common.upload.colleague'),
                            canRetry: false,
                        });
                    }
                    setAsksAgain(true);

                    return onPromisesNeeded?.();
            }
        });
    };

    /** What of this person is there. The film of a colleague is not theirs to throw away. */
    const ownBytes = there?.isOwn ? there.bytes : 0;

    const answer = (isYes: boolean) => {
        ask(null);

        if (question?.kind === 'more') {
            const { file, isNext } = question;
            // Another tab goes on sending the same film while this is read: with the exact number the question would never end.
            const all = there?.ofBytes ?? 0;

            if (isYes && isNext) {
                stopOwed.current = all;
                void start(file);
            } else if (isYes) {
                throwAway(file, all);
            } else if (!isNext) {
                void start(file);
            }
        } else if (isYes && shown.kind === 'running') {
            throwAway(shown.file, ownBytes + (there?.onItsWay ?? 0));
        }
    };

    // Pieces that are there prove that it is the film that was promised, until the server asks again.
    const isPromised =
        promises === undefined ||
        (ownBytes > 0 && !asksAgain) ||
        Object.values(promises.given).every(Boolean);
    const hint = isPromised
        ? t('videos_common.upload.hint', {
              mb: number(limits.maxMb),
              minutes: number(limits.maxMinutes),
          })
        : t('videos_common.problem.promises_missing');

    return (
        <div ref={box} className="flex flex-col gap-2">
            {shown.kind === 'stopped' && shown.isSignedOut ? (
                <SignedOutNote />
            ) : null}
            <FileUploadView
                state={card(shown, there, isPromised)}
                label={t(
                    there === null
                        ? 'videos_common.upload.choose'
                        : 'videos_common.upload.choose_same',
                )}
                hint={hint}
                accept={ACCEPT}
                disabled={!isPromised}
                onPick={(file) => void start(file)}
                onCancel={() => {
                    if (ownBytes > 0) {
                        ask({ kind: 'stop' });
                    } else if (shown.kind === 'running') {
                        throwAway(shown.file, 0);
                    }
                }}
                onRetry={() => {
                    if (shown.kind === 'stopped') {
                        void start(shown.file);
                    }
                }}
                onRemove={
                    shown.kind === 'stopped'
                        ? () => setShown({ kind: 'idle' })
                        : undefined
                }
            />
            <p
                role="status"
                className="max-w-sm text-caption-regular text-text-secondary empty:hidden"
            >
                {isRunning
                    ? t(
                          shown.step.kind === 'waiting'
                              ? shown.step.why === 'line'
                                  ? 'videos_common.upload.no_line'
                                  : 'videos_common.problem.storage_low_waits'
                              : shown.step.kind === 'checking'
                                ? 'videos_common.upload.checking'
                                : 'videos_common.upload.keep_open',
                      )
                    : null}
            </p>
            {!isRunning &&
            shown.kind !== 'whole' &&
            there !== null &&
            there.bytes > 0 ? (
                <p className="max-w-sm text-caption-regular text-text-secondary">
                    {t('videos_common.upload.go_on', {
                        done: formatBytes(there.bytes, digits),
                        total: formatBytes(there.ofBytes, digits),
                        until: dateTime(there.until),
                    })}
                </p>
            ) : null}
            {shown.kind === 'stopped' && shown.running !== undefined ? (
                <Link
                    href={shown.running.href}
                    className="inline-flex min-h-touch items-center break-words text-text-link underline underline-offset-4"
                >
                    {t('videos_common.upload.to_running', {
                        title: shown.running.title,
                    })}
                </Link>
            ) : null}
            {/* When the film is whole there is nothing left to ask. */}
            {question !== null && (question.kind === 'more' || isRunning) ? (
                <ConfirmDialog
                    open
                    onOpenChange={() => answer(false)}
                    tone="danger"
                    title={t('videos_common.upload.stop_title')}
                    description={[
                        t('videos_common.upload.stop_text', {
                            done: formatBytes(ownBytes, digits),
                        }),
                        // The staff have no number for the month.
                        ...(promises === undefined
                            ? [t('videos_common.upload.stop_counts')]
                            : []),
                    ].join(' ')}
                    confirmLabel={t('videos_common.upload.stop_confirm')}
                    onConfirm={() => answer(true)}
                />
            ) : null}
        </div>
    );
}

function card(
    shown: Shown,
    there: FilmThere | null,
    isPromised: boolean,
): FileUploadState {
    switch (shown.kind) {
        case 'idle':
            return { kind: 'idle' };
        case 'running':
            return {
                kind: 'uploading',
                fileName: shown.file.name,
                loaded:
                    (shown.step.kind === 'checking'
                        ? null
                        : shown.step.bytes) ??
                    there?.bytes ??
                    0,
                total: shown.file.size,
            };
        case 'whole':
            return {
                kind: 'done',
                fileName: shown.file.name,
                bytes: shown.file.size,
            };
        case 'stopped':
            return {
                kind: 'error',
                fileName: shown.file.name,
                message: shown.message,
                canRetry: shown.canRetry && isPromised,
            };
    }
}

/**
 * The buttons of the card change with what happens: "choose" goes when the film is on its way, "cancel" when it stops. Whoever stood
 * on one that is gone is led to the first one that came, not to the top of the page. Whoever is elsewhere is left alone.
 */
function useKeptFocus(kind: Shown['kind']) {
    const box = useRef<HTMLDivElement>(null);
    const wasInside = useRef(false);

    useEffect(() => {
        const lead = () => {
            if (wasInside.current && document.activeElement === document.body) {
                box.current
                    ?.querySelector<HTMLElement>('button:enabled')
                    ?.focus({ preventScroll: true });
            }
        };
        lead();
        // A question that closes gives the focus back a moment later, here to a button that is gone.
        const timer = setTimeout(lead);

        return () => clearTimeout(timer);
    }, [kind]);

    return {
        box,
        keepFocus: (isFromDialog: boolean) => {
            wasInside.current =
                isFromDialog ||
                (box.current?.contains(document.activeElement) ?? false);
        },
    };
}

/** While a film is on its way: the browser asks before the page is closed, and the phone does not go dark. */
function useKeepOpen(isRunning: boolean) {
    useEffect(() => {
        if (!isRunning) {
            return;
        }
        let isOver = false;
        let lock: WakeLockSentinel | null = null;
        const ask = (event: BeforeUnloadEvent) => event.preventDefault();
        // The browser takes the lock away when the page is not seen; it is asked for again when the page is back.
        const stayAwake = async () => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            try {
                const got = await navigator.wakeLock.request('screen');

                if (isOver) {
                    await got.release();
                } else {
                    lock = got;
                }
            } catch {
                // An old browser, or a phone that saves power. The words beside the bar say to keep the page open.
            }
        };

        void stayAwake();
        window.addEventListener('beforeunload', ask);
        document.addEventListener('visibilitychange', stayAwake);

        return () => {
            isOver = true;
            void lock?.release().catch(() => undefined);
            window.removeEventListener('beforeunload', ask);
            document.removeEventListener('visibilitychange', stayAwake);
        };
    }, [isRunning]);
}
