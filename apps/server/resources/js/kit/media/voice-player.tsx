// The recording a patient made for the doctor: for the doctor who listens and for the patient who hears it again.
//
// "Listen" fetches the whole sound once and plays it from memory. An <audio> with the address of the server would not play on an
// iPhone (Safari asks for a part of the file, and the server gives only the whole), and it would ask the server again at every
// jump. One fetch is one line in the access log of the patient, however often it is heard while the page stands open.
import { Play } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { noteAnswer } from '@/lib/forget-history';

export type VoicePlayerProps = {
    /** The signed address; it lives a few minutes. Another address of the same recording changes nothing that plays. */
    url: string;
    /** When it was recorded: this tells one recording from the next. */
    recordedAt: string;
    /** What a screen reader says for the controls, already in the language of the page. */
    label: string;
    /** Asks the server for a fresh address when the old one is refused; null when there is none. Used once a press. */
    renew?: () => Promise<string | null>;
};

type Trouble = 'expired' | 'gone' | 'lost' | 'unplayable';

export function VoicePlayer(props: VoicePlayerProps) {
    return <Player key={props.recordedAt} {...props} />;
}

function Player({ url, label, renew }: VoicePlayerProps) {
    const { t } = useI18n();
    const [sound, setSound] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [trouble, setTrouble] = useState<Trouble | null>(null);
    const audio = useRef<HTMLAudioElement>(null);
    const asking = useRef<AbortController | null>(null);

    // Leaving the page stops the fetch.
    useEffect(() => () => asking.current?.abort(), []);

    useEffect(() => {
        if (sound === null) {
            return;
        }

        // The button that was pressed is gone: the keyboard goes on at the controls.
        audio.current?.focus({ preventScroll: true });
        // After a long wait an iPhone no longer counts the press and refuses to start by itself: the controls stand there ready.
        // A sound it cannot read comes as an error of the element.
        audio.current?.play().catch(() => undefined);

        return () => URL.revokeObjectURL(sound);
    }, [sound]);

    const listen = async () => {
        if (asking.current !== null) {
            return;
        }

        const asked = new AbortController();
        asking.current = asked;
        setLoading(true);
        // Taken away first, so that the same words are read out again.
        setTrouble(null);

        let got = await fetchSound(url, asked.signal);

        if (got === 'expired' && renew !== undefined && !asked.signal.aborted) {
            const fresh = await renew();

            if (fresh !== null && !asked.signal.aborted) {
                got = await fetchSound(fresh, asked.signal);
            }
        }

        if (asked.signal.aborted) {
            return;
        }

        asking.current = null;
        setLoading(false);

        if (typeof got === 'string') {
            setTrouble(got);
        } else {
            setSound(URL.createObjectURL(got));
        }
    };

    if (sound !== null) {
        return (
            // Nobody writes down what a patient said, so there are no captions.
            // oxlint-disable-next-line jsx-a11y/media-has-caption
            <audio
                ref={audio}
                controls
                controlsList="nodownload"
                src={sound}
                aria-label={label}
                className="w-full min-w-0"
                onError={() => {
                    setSound(null);
                    setTrouble('unplayable');
                }}
            />
        );
    }

    return (
        <div className="flex min-w-0 flex-col items-start gap-3">
            {trouble === null ? null : (
                <Alert
                    tone="danger"
                    announce
                    title={t(`booking.sound.${trouble}`)}
                    className="w-full"
                />
            )}
            {trouble === 'unplayable' ? null : (
                <Button
                    variant="secondary"
                    icon={Play}
                    loading={loading}
                    onClick={() => void listen()}
                    className="h-auto max-w-full py-2 whitespace-normal"
                >
                    {t(
                        trouble === null
                            ? 'booking.sound.listen'
                            : 'booking.sound.try_again',
                    )}
                </Button>
            )}
        </div>
    );
}

/** The whole sound, or why there is none. */
async function fetchSound(
    url: string,
    signal: AbortSignal,
): Promise<Blob | Trouble> {
    try {
        const answer = await fetch(url, { credentials: 'same-origin', signal });
        const type = answer.headers.get('Content-Type') ?? '';

        noteAnswer(answer);

        if (answer.status === 404) {
            return 'gone';
        }

        // A login that ended answers with the page of the sign-in.
        if (
            answer.status === 401 ||
            answer.status === 403 ||
            (answer.ok && !type.startsWith('audio/'))
        ) {
            return 'expired';
        }

        if (!answer.ok) {
            return 'lost';
        }

        // OGG plays on an iPhone from iOS 18.4 on (WebKit, Safari 18.4); an older one says so here, before the sound is loaded.
        return document.createElement('audio').canPlayType(type) === ''
            ? 'unplayable'
            : await answer.blob();
    } catch {
        return 'lost';
    }
}
