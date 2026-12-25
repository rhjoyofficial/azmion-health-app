// The recording for the doctor (plan-WP-12 decision 24): press, speak, hear it, send it. It is a second way to say what the form
// asks, never the only one: a phone that cannot record is told to write.
//
// The recording that was not sent yet lives in the memory of this page only. A line that dies, a refusal, a call that comes in:
// it is still there and can be sent again. A stored one is fetched whole and played from memory, because the server answers no
// request for a part of a file and its address lives a few minutes only.
import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { Mic, Play, RotateCcw, Send, Square, Trash2 } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { AccountCard } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { OtherErrors } from '@/kit/forms/other-errors';
import { formatClock } from '@/kit/booking/clock';
import { useI18n } from '@/kit/i18n/i18n';
import type { VoiceNote, VoiceStep } from '@/types/booking-pages';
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

export function VoiceRecorder({ step }: { step: VoiceStep }) {
    const { t } = useI18n();

    return (
        <AccountCard
            title={t('booking_steps.voice.title')}
            description={t('booking_steps.voice.intro')}
        >
            {step.note === null ? null : (
                <StoredNote note={step.note} removeUrl={step.removeUrl} />
            )}
            {step.uploadUrl === null ? null : (
                <Recorder step={step} uploadUrl={step.uploadUrl} />
            )}
        </AccountCard>
    );
}

function Recorder({ step, uploadUrl }: { step: VoiceStep; uploadUrl: string }) {
    const { t, digits } = useI18n();
    const [type] = useState(recordingType);
    const [phase, setPhase] = useState<'idle' | 'asking' | 'recording'>('idle');
    const [seconds, setSeconds] = useState(0);
    const [taken, setTaken] = useState<Taken | null>(null);
    const [trouble, setTrouble] = useState<Trouble | null>(null);
    const recorder = useRef<MediaRecorder | null>(null);
    const gone = useRef(false);
    const { busy, lost, errors, clear, send } = useSend();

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

    // The browser asks before it closes the page over a recording that is nowhere else.
    const unsent = taken !== null || phase === 'recording';

    useEffect(() => {
        if (!unsent) {
            return;
        }

        const ask = (event: BeforeUnloadEvent) => event.preventDefault();

        window.addEventListener('beforeunload', ask);

        return () => window.removeEventListener('beforeunload', ask);
    }, [unsent]);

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

    const upload = () => {
        if (taken === null) {
            return;
        }

        setTrouble(null);

        if (taken.blob.size > step.maxMb * MB) {
            setTrouble('too_big');

            return;
        }

        send(
            'post',
            uploadUrl,
            {
                recording: new File([taken.blob], 'recording', {
                    type: taken.blob.type,
                }),
            },
            { onDone: () => setTaken(null) },
        );
    };

    if (type === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('booking_steps.voice.cannot')}
            </p>
        );
    }

    return (
        <div className="flex min-w-0 flex-col gap-4">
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
                    <Button variant="danger" icon={Square} onClick={stop}>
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
                    variant="secondary"
                    icon={Mic}
                    loading={phase === 'asking'}
                    onClick={() => void record()}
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
                    <LostLine
                        shown={lost}
                        words={t('booking_steps.lost.recording')}
                    />
                    <LimitLine sending={busy} />
                    <div className="flex flex-wrap gap-3">
                        <Button icon={Send} loading={busy} onClick={upload}>
                            {t('booking_steps.voice.send')}
                        </Button>
                        <Button
                            variant="secondary"
                            icon={RotateCcw}
                            disabled={busy}
                            onClick={() => {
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
    const [sound, setSound] = useState<{ of: string; url: string } | null>(
        null,
    );
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [asking, setAsking] = useState(false);
    const { busy, lost, errors, clear, send } = useSend();
    // A new recording has another time; its address changes at every visit.
    const current = sound?.of === note.recordedAt ? sound : null;
    const soundUrl = sound?.url;

    useEffect(
        () => () => {
            if (soundUrl !== undefined) {
                URL.revokeObjectURL(soundUrl);
            }
        },
        [soundUrl],
    );

    const load = async () => {
        setFailed(false);
        setLoading(true);

        // The address may have run out while the page stood open: then a fresh one, once.
        const blob =
            (await fetchSound(note.url)) ??
            (await freshUrl().then((url) =>
                url === null ? null : fetchSound(url),
            ));

        setLoading(false);

        if (blob === null) {
            setFailed(true);
        } else {
            setSound({ of: note.recordedAt, url: URL.createObjectURL(blob) });
        }
    };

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
            {failed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('booking_steps.voice.trouble.play')}
                />
            ) : null}
            {current === null ? null : (
                /* oxlint-disable-next-line jsx-a11y/media-has-caption, jsx-a11y/no-autofocus -- a voice note; it plays because "Listen" was pressed */
                <audio
                    controls
                    autoPlay
                    src={current.url}
                    aria-label={t('booking_steps.voice.listen_stored')}
                    className="w-full min-w-0"
                />
            )}
            <div className="flex flex-wrap gap-3">
                {current === null ? (
                    <Button
                        variant="secondary"
                        icon={Play}
                        loading={loading}
                        onClick={() => void load()}
                    >
                        {t('booking_steps.voice.listen')}
                    </Button>
                ) : null}
                {removeUrl === null ? null : (
                    <Button
                        variant="ghost"
                        icon={Trash2}
                        onClick={() => {
                            clear();
                            setAsking(true);
                        }}
                    >
                        {t('booking_steps.voice.remove')}
                    </Button>
                )}
            </div>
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
                    <LostLine
                        shown={lost}
                        words={t('booking_steps.lost.try_again')}
                    />
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            )}
        </div>
    );
}

/** The whole sound, or null: no connection, no right, an address that ran out. */
async function fetchSound(url: string): Promise<Blob | null> {
    try {
        const answer = await fetch(url, { credentials: 'same-origin' });

        // A session that ended answers with the page of the sign-in.
        return answer.ok &&
            (answer.headers.get('Content-Type') ?? '').startsWith('audio/')
            ? await answer.blob()
            : null;
    } catch {
        return null;
    }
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
