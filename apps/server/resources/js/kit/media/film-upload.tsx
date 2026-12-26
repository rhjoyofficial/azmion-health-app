// The field that brings the film of a health video (plan-WP-23 decisions 1 to 4), for doctors and staff. It draws the card of
// FileUpload; send-film.ts sends the pieces.
//
// A browser cannot open the film again by itself after the page was closed: the field says how much is there and asks for the same
// film again. The name of the file stands on the card only, and goes nowhere.
import { useEffect, useRef, useState } from 'react';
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
import { FilmStopped, filmExtension, sendFilm } from './send-film';
import type {
    FilmPromises,
    FilmStep,
    FilmThere,
    SendFilmOptions,
} from './send-film';
import { SignedOutNote } from './signed-out';

/** A promise belongs to one upload: after these answers of the server a company film needs the ticks again. */
const ASKS_AGAIN = [
    'upload_ended',
    'upload_of_somebody_else',
    'promises_missing',
    'wording_changed',
];

/** After these nothing of the film is on the server any more: it looked at the first piece and threw it away, or the time is over. */
const LEAVES_NOTHING = ['upload_ended', 'not_a_film', 'kind_not_taken'];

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
      };

export function FilmUpload({
    upload,
    limits,
    film,
    promises,
    onPromisesNeeded,
    onSending,
    onWhole,
    inTurn,
}: FilmUploadProps) {
    const { t, digits } = useI18n();
    const { dateTime, number } = useFormat();
    const [shown, setNow] = useState<Shown>({ kind: 'idle' });
    // What this page knows is newer than what it was opened with.
    const [there, setThere] = useState<FilmThere | null>(film.uploaded);
    const [asksAgain, setAsksAgain] = useState(false);
    const running = useRef<AbortController | null>(null);
    const isRunning = shown.kind === 'running';
    const { box, keepFocus } = useKeptFocus(shown.kind);

    const setShown = (next: Shown) => {
        keepFocus();
        setNow(next);
    };

    const isSending = isRunning || shown.kind === 'whole';

    useEffect(() => {
        onSending?.(isSending);

        return () => onSending?.(false);
    }, [isSending, onSending]);
    useEffect(() => () => running.current?.abort(), []);
    useKeepOpen(isRunning);

    /** The words that name a limit get it; the others have no place for it. */
    const problem = (code: string) =>
        t(`videos_common.problem.${code}`, { mb: number(limits.maxMb) });

    const words = (stop: FilmStopped): string => {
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
        setShown({ kind: 'running', file, step: { kind: 'checking' } });

        try {
            await sendFilm(file, {
                urls: upload,
                extension,
                promises,
                signal: controller.signal,
                onStep: (step) => setShown({ kind: 'running', file, step }),
                onThere: setThere,
                inTurn,
            });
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
            });

            if (isForPromises) {
                setAsksAgain(true);
                onPromisesNeeded?.();
            }
        }
    };

    // Pieces that are there prove that it is the film that was promised, until the server asks again.
    const isPromised =
        promises === undefined ||
        (there !== null && there.bytes > 0 && !asksAgain) ||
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
                    running.current?.abort();
                    setShown({ kind: 'idle' });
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
        if (wasInside.current && document.activeElement === document.body) {
            box.current
                ?.querySelector<HTMLElement>('button:enabled')
                ?.focus({ preventScroll: true });
        }
    }, [kind]);

    return {
        box,
        keepFocus: () => {
            wasInside.current =
                box.current?.contains(document.activeElement) ?? false;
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
