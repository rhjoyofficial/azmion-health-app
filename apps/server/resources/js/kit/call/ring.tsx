// The bell: the doctor calls, on the open page of whoever stands for the patient. It rings with a sound the browser makes itself (no
// file), shakes the phone where that works, and falls silent when the server says so.
import { Phone, PhoneOff } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { Avatar } from '@/kit/display/avatar';
import { useI18n } from '@/kit/i18n/i18n';
import { doctorName } from './head';
import type { CallDoctor } from '@/types/calls-pages';

const PAUSE_MS = 2500;

/** Two short tones, again and again. A browser that has heard no tap yet stays silent; the page is loud enough to see. */
function useBell(): void {
    useEffect(() => {
        const Context = window.AudioContext as typeof AudioContext | undefined;
        const audio = Context === undefined ? null : new Context();
        const ring = () => {
            navigator.vibrate?.([300, 150, 300]);

            if (audio === null) {
                return;
            }
            void audio.resume().catch(() => undefined);

            for (const [at, tone] of [
                [0, 660],
                [0.35, 880],
            ] as const) {
                const sound = audio.createOscillator();
                const volume = audio.createGain();
                const from = audio.currentTime + at;
                sound.frequency.value = tone;
                volume.gain.setValueAtTime(0.0001, from);
                volume.gain.exponentialRampToValueAtTime(0.25, from + 0.03);
                volume.gain.exponentialRampToValueAtTime(0.0001, from + 0.3);
                sound.connect(volume).connect(audio.destination);
                sound.start(from);
                sound.stop(from + 0.32);
            }
        };
        ring();
        const timer = window.setInterval(ring, PAUSE_MS);

        return () => {
            window.clearInterval(timer);
            navigator.vibrate?.(0);
            void audio?.close();
        };
    }, []);
}

export function Ring({
    doctor,
    onAccept,
    onDecline,
    isBusy,
}: {
    doctor: CallDoctor;
    onAccept: () => void;
    onDecline: () => void;
    isBusy: boolean;
}) {
    const { t } = useI18n();
    const box = useRef<HTMLDivElement>(null);
    const name = doctorName({ doctor }, t('call.role.doctor'));
    useBell();

    useEffect(() => {
        box.current?.scrollIntoView?.({ block: 'center' });
        box.current?.focus({ preventScroll: true });
    }, []);

    return (
        <div
            ref={box}
            role="alertdialog"
            aria-label={t('call.ring.title', { name })}
            tabIndex={-1}
            className="flex min-w-0 flex-col items-center gap-4 rounded-lg border-2 border-border-focus bg-surface-card p-6 text-center outline-none"
        >
            <Avatar name={name} src={doctor.photoSmallUrl} size="l" />
            <p className="text-h2 text-text-primary">
                {t('call.ring.title', { name })}
            </p>
            <div className="flex w-full flex-wrap justify-center gap-3">
                <Button
                    icon={Phone}
                    loading={isBusy}
                    onClick={onAccept}
                    className="max-sm:w-full"
                >
                    {t('call.ring.accept')}
                </Button>
                <Button
                    variant="secondary"
                    icon={PhoneOff}
                    onClick={onDecline}
                    className="max-sm:w-full"
                >
                    {t('call.ring.decline')}
                </Button>
            </div>
        </div>
    );
}
