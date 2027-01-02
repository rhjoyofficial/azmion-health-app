// The recording for the doctor (plan-WP-12 decision 24): press, speak, hear it, send it. It is a second way to say what the form
// asks, never the only one: a phone that cannot record is told to write.
//
// The recording that was not sent yet lives in the memory of this page only. A line that dies, a refusal, a call that comes in:
// it is still there and can be sent again. A stored one is fetched whole and played from memory, because the server answers no
// request for a part of a file and its address lives a few minutes only.
import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { Mic, RotateCcw, Send, Square, Trash2 } from 'lucide-react';
import {
    useEffect,
    useEffectEvent,
    useImperativeHandle,
    useRef,
    useState,
} from 'react';
import type { Ref } from 'react';
import { AccountCard } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FileCheckNote } from '@/kit/feedback/file-check-note';
import { OtherErrors } from '@/kit/forms/other-errors';
import { VoicePlayer } from '@/kit/media/voice-player';
import { formatClock } from '@/kit/booking/clock';
import { useI18n } from '@/kit/i18n/i18n';
import type { VoiceNote, VoiceStep } from '@/types/booking-pages';
import type { Waiting } from './intake-section';
import { useUnsaved } from './leave-guard';
import { LostLine } from './lost-line';
import { partOf, useSend } from './use-send';

/** What the server can read (SoundLength), the best first. WebM is not among them. */
const TYPES = [
    'audio/mp4;codecs=mp4a.40.2',
    'audio/mp4',
    'audio/ogg;codecs=opus',
];

/** Speech. Two minutes are about half a megabyte. */
const BITS_PER_SECOND = 32_000;

const MB = 1_048_576;

/** The type this browser records, or null: then the form is the way. */
export function recordingType(): string | null {
    if (
        typeof MediaRecorder === 'undefined' ||
        typeof navigator.mediaDevices?.getUserMedia !== 'function'
    ) {
        return null;
    }

    return TYPES.find((type) => MediaRecorder.isTypeSupported(type)) ?? null;
}

type Trouble = 'denied' | 'no_microphone' | 'nothing' | 'too_big' | 'play';

type Taken = { blob: Blob; url: string; seconds: number };

export type VoiceHandle = {
    /** True when a recording was made and not sent. One that is still running stops with the question. */
    hasUnsent: () => boolean;
    /** Sends it, and only it: whoever asks has seen to the words. */
    sendFirst: (waiting: Waiting) => void;
};

export function VoiceRecorder({
    step,
    saveWords,
    isLeaving = false,
    ref,
}: {
    step: VoiceStep;
    /** Saves the typed words of the page, when they can be saved. The recording goes either way. */
    saveWords?: (waiting: Waiting) => void;
    /** Another page is on its way: nothing new is recorded, for it would be taken away. */
    isLeaving?: boolean;
    /** For a page with a button that leaves it ("Pay"). */
    ref?: Ref<VoiceHandle>;
}) {
    const { t } = useI18n();

    return (
        <AccountCard
            title={t('booking_steps.voice.title')}
            description={
                step.uploadUrl === null
                    ? undefined
                    : t('booking_steps.voice.intro')
            }
        >
            {step.note === null ? null : (
                <StoredNote note={step.note} removeUrl={step.removeUrl} />
            )}
            {step.uploadUrl === null ? null : (
                <Recorder
                    step={step}
                    uploadUrl={step.uploadUrl}
                    saveWords={saveWords}
                    isLeaving={isLeaving}
                    handle={ref}
                />
            )}
        </AccountCard>
    );
}

function Recorder({
    step,
    uploadUrl,
    saveWords = ({ next }) => void next(false),
    isLeaving,
    handle,
}: {
    step: VoiceStep;
    uploadUrl: string;
    saveWords?: (waiting: Waiting) => void;
    isLeaving: boolean;
    handle?: Ref<VoiceHandle>;
}) {
    const { t, digits } = useI18n();
    const [type] = useState(recordingType);
    const [phase, setPhase] = useState<'idle' | 'asking' | 'recording'>('idle');
    const [seconds, setSeconds] = useState(0);
    const [taken, setTaken] = useState<Taken | null>(null);
    const [trouble, setTrouble] = useState<Trouble | null>(null);
    const recorder = useRef<MediaRecorder | null>(null);
    const gone = useRef(false);
    const leaves = useRef(isLeaving);
    const { busy: isSending, lost, errors, clear, send } = useSend();
    /** The words go first. */
    const [isWaiting, setIsWaiting] = useState(false);
    const busy = isSending || isWaiting;

    useEffect(() => {
        leaves.current = isLeaving;
    }, [isLeaving]);

    // Leaving the page switches the microphone off.
    useEffect(() => {
        gone.current = false;

        return () => {
            gone.current = true;
            release(recorder.current);
        };
    }, []);

    const takenUrl = taken?.url;

    useEffect(
        () => () => {
            if (takenUrl !== undefined) {
                URL.revokeObjectURL(takenUrl);
            }
        },
        [takenUrl],
    );

    /** The last recording of this page is with the server. */
    const hasArrived = useRef(false);
    /** What "Pay" waits for. */
    const afterwards = useRef<Waiting | null>(null);
    const took = () => {
        const then = afterwards.current;

        afterwards.current = null;

        return then;
    };
    // The pressed button goes away, or is shut while something is on its way, and the browser drops the focus. It goes to the button
    // that stands there now, but only after a press here: a recording that ends by itself takes nobody away from what they type.
    const button = useRef<HTMLButtonElement>(null);
    const isPressed = useRef(false);

    useEffect(() => {
        if (!isPressed.current || phase === 'asking' || busy) {
            return;
        }

        isPressed.current = false;

        if (document.activeElement === document.body) {
            button.current?.focus({ preventScroll: true });
        }
    }, [phase, taken, busy]);

    const unsent = taken !== null || phase === 'recording';

    useUnsaved('recording', unsent);

    const stop = () => {
        if (recorder.current?.state === 'recording') {
            recorder.current.stop();
        }
    };

    const tick = useEffectEvent((startedAt: number) => {
        const passed = Math.floor((performance.now() - startedAt) / 1000);

        setSeconds(Math.min(passed, step.maxSeconds));

        if (passed >= step.maxSeconds) {
            stop();
        }
    });

    useEffect(() => {
        if (phase !== 'recording') {
            return;
        }

        const startedAt = performance.now();
        const timer = window.setInterval(() => tick(startedAt), 250);

        return () => window.clearInterval(timer);
    }, [phase]);

    const record = async () => {
        if (type === null || phase !== 'idle') {
            return;
        }

        clear();
        hasArrived.current = false;
        setTrouble(null);
        setPhase('asking');

        let stream: MediaStream;

        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (error) {
            setPhase('idle');
            setTrouble(
                error instanceof DOMException &&
                    error.name === 'NotAllowedError'
                    ? 'denied'
                    : 'no_microphone',
            );

            return;
        }

        // "Pay" was pressed while the phone asked: the page that comes would take away what is said now (WALK-W12A-4, 5).
        if (leaves.current) {
            stream.getTracks().forEach((track) => track.stop());
            setPhase('idle');

            return;
        }

        const made = new MediaRecorder(stream, {
            mimeType: type,
            audioBitsPerSecond: BITS_PER_SECOND,
        });
        const pieces: Blob[] = [];
        const startedAt = performance.now();

        recorder.current = made;

        // The page was left while the phone asked for the microphone.
        if (gone.current) {
            release(made);

            return;
        }

        made.addEventListener('dataavailable', (event) => {
            if (event.data.size > 0) {
                pieces.push(event.data);
            }
        });
        // Also when the phone takes the microphone away (a call comes in): what was said until then is kept.
        made.addEventListener('stop', () => {
            release(made);

            if (gone.current) {
                return;
            }

            setPhase('idle');

            const blob = new Blob(pieces, { type: type.split(';')[0] });

            if (blob.size === 0) {
                setTrouble('nothing');

                return;
            }

            setTaken({
                blob,
                url: URL.createObjectURL(blob),
                seconds: Math.max(
                    1,
                    Math.min(
                        step.maxSeconds,
                        Math.round((performance.now() - startedAt) / 1000),
                    ),
                ),
            });
        });
        // A piece every second: a long recording does not wait in the recorder for its end.
        made.start(1000);
        setSeconds(0);
        setPhase('recording');
    };

    /** The recording, when it can be sent. */
    const sendable = (): Taken | null => {
        setTrouble(null);

        if (taken !== null && taken.blob.size > step.maxMb * MB) {
            setTrouble('too_big');

            return null;
        }

        return taken;
    };

    const upload = () => {
        const sound = sendable();

        if (sound === null || busy) {
            return;
        }

        // The answer may be another page, when the held time is over: then the words are safe already.
        setIsWaiting(true);
        const goOn = () => {
            setIsWaiting(false);
            transmit(sound);

            return true;
        };

        saveWords({
            next: goOn,
            failed: goOn,
            dropped: () => setIsWaiting(false),
        });
    };

    const transmit = ({ blob }: Taken) =>
        send(
            'post',
            uploadUrl,
            {
                recording: new File([blob], 'recording', { type: blob.type }),
            },
            {
                saves: 'recording',
                onDone: (_page, isElsewhere) => {
                    setTaken(null);
                    hasArrived.current = true;

                    return took()?.next(isElsewhere);
                },
                onRefused: (why) =>
                    took()?.failed(why === 'line' || why === 'server'),
                onInterrupted: () => took()?.dropped(),
            },
        );

    useImperativeHandle(handle, () => ({
        hasUnsent: () => {
            stop();

            return unsent;
        },
        // Is it on its way already? Then nothing is sent twice, and that one goes on from here.
        sendFirst: (waiting) => {
            took()?.dropped();

            if (isSending) {
                afterwards.current = waiting;

                return;
            }

            const sound = sendable();

            if (sound === null) {
                // It arrived while the question was open.
                if (hasArrived.current) {
                    waiting.next(false);
                } else {
                    waiting.failed();
                }

                return;
            }

            afterwards.current = waiting;
            transmit(sound);
        },
    }));

    if (type === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('booking_steps.voice.cannot')}
            </p>
        );
    }

    return (
        <div className="flex min-w-0 flex-col gap-4">
            {step.earlierGone ? (
                <Alert
                    tone="info"
                    title={t('booking_steps.voice.earlier_gone')}
                />
            ) : null}
            <OtherErrors errors={errors} fields={[]} />
            {trouble === null ? null : (
                <Alert
                    tone="danger"
                    announce
                    title={t(`booking_steps.voice.trouble.${trouble}`)}
                />
            )}
            {phase === 'recording' ? (
                <div className="flex flex-wrap items-center gap-4">
                    <Button
                        ref={button}
                        variant="danger"
                        icon={Square}
                        onClick={() => {
                            isPressed.current = true;
                            stop();
                        }}
                    >
                        {t('booking_steps.voice.stop')}
                    </Button>
                    <p className="flex items-center gap-2 text-body-strong text-text-primary">
                        <span
                            aria-hidden
                            className="size-3 animate-pulse rounded-full bg-surface-danger motion-reduce:animate-none"
                        />
                        <span role="status">
                            {t('booking_steps.voice.recording')}
                        </span>
                        <span role="timer" className="tabular-nums">
                            {formatClock(seconds, digits)} /{' '}
                            {formatClock(step.maxSeconds, digits)}
                        </span>
                    </p>
                </div>
            ) : taken === null ? (
                <Button
                    ref={button}
                    variant="secondary"
                    icon={Mic}
                    loading={phase === 'asking'}
                    onClick={() => {
                        isPressed.current = true;
                        void record();
                    }}
                    className="h-auto max-w-full self-start py-2 whitespace-normal"
                >
                    {t(
                        step.note === null
                            ? 'booking_steps.voice.start'
                            : 'booking_steps.voice.start_new',
                    )}
                </Button>
            ) : (
                <div className="flex min-w-0 flex-col gap-3">
                    <p role="status" className="text-body text-text-primary">
                        {t('booking_steps.voice.taken', {
                            time: formatClock(taken.seconds, digits),
                        })}
                    </p>
                    {/* oxlint-disable-next-line jsx-a11y/media-has-caption -- the person's own voice, just recorded */}
                    <audio
                        controls
                        src={taken.url}
                        aria-label={t('booking_steps.voice.listen_taken')}
                        className="w-full min-w-0"
                    />
                    <LostLine lost={lost} what="recording" />
                    <LimitLine sending={busy} />
                    <div className="flex flex-wrap gap-3">
                        <Button
                            ref={button}
                            icon={Send}
                            loading={busy}
                            onClick={() => {
                                isPressed.current = true;
                                upload();
                            }}
                        >
                            {t('booking_steps.voice.send')}
                        </Button>
                        <Button
                            variant="secondary"
                            icon={RotateCcw}
                            disabled={busy}
                            onClick={() => {
                                isPressed.current = true;
                                setTaken(null);
                                void record();
                            }}
                        >
                            {t('booking_steps.voice.again')}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

function release(recorder: MediaRecorder | null) {
    recorder?.stream.getTracks().forEach((track) => track.stop());
}

function StoredNote({
    note,
    removeUrl,
}: {
    note: VoiceNote;
    removeUrl: string | null;
}) {
    const { t, digits } = useI18n();
    const [asking, setAsking] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();

    return (
        <div className="flex min-w-0 flex-col gap-3 rounded-md border border-border-default p-4">
            <p className="text-body-strong text-text-primary">
                {t('booking_steps.voice.stored', {
                    time: formatClock(note.seconds, digits),
                })}
            </p>
            <p className="text-small text-text-secondary">
                <DateText value={note.recordedAt} mode="datetime" />
            </p>
            {note.url === null ? (
                <FileCheckNote
                    recording
                    check={note.check ?? 'waiting'}
                    onAgain={freshUrl}
                />
            ) : (
                <VoicePlayer
                    url={note.url}
                    recordedAt={note.recordedAt}
                    label={t('booking_steps.voice.listen_stored')}
                    renew={freshUrl}
                />
            )}
            {removeUrl === null ? null : (
                <Button
                    variant="ghost"
                    className="self-start"
                    icon={Trash2}
                    onClick={() => {
                        clear();
                        setAsking(true);
                    }}
                >
                    {t('booking_steps.voice.remove')}
                </Button>
            )}
            {removeUrl === null ? null : (
                <ConfirmDialog
                    open={asking}
                    onOpenChange={setAsking}
                    tone="danger"
                    icon={Trash2}
                    title={t('booking_steps.voice.remove_title')}
                    description={t('booking_steps.voice.remove_body')}
                    confirmLabel={t('booking_steps.voice.remove')}
                    busy={busy}
                    onConfirm={() =>
                        send(
                            'delete',
                            removeUrl,
                            {},
                            { onDone: () => setAsking(false) },
                        )
                    }
                >
                    <OtherErrors errors={errors} fields={[]} />
                    <LostLine lost={lost} what="try_again" />
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            )}
        </div>
    );
}

/** The address of the recording as the server gives it now. */
function freshUrl(): Promise<string | null> {
    return new Promise((resolve) => {
        router.reload({
            only: ['voice', 'own'],
            onSuccess: (page: Page) =>
                resolve(partOf<VoiceStep>(page, 'voice')?.note?.url ?? null),
            onNetworkError: () => false,
            // After onSuccess this changes nothing.
            onFinish: () => resolve(null),
        });
    });
}
