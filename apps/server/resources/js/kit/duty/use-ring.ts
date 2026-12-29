// The ring of the duty desk: two short tones every three seconds while an offer is open. A browser plays nothing before the person
// has pressed something on the page, so the sound begins with the first press, wherever it is, and the page says whether it is ready.
import { useCallback, useEffect, useRef, useState } from 'react';

const AGAIN_MS = 3_000;

function twoTones(sound: AudioContext): void {
    [0, 0.25].forEach((after, at) => {
        const tone = sound.createOscillator();
        const volume = sound.createGain();
        const from = sound.currentTime + after;

        tone.frequency.value = at === 0 ? 660 : 880;
        volume.gain.setValueAtTime(0.0001, from);
        volume.gain.exponentialRampToValueAtTime(0.4, from + 0.02);
        volume.gain.exponentialRampToValueAtTime(0.0001, from + 0.2);
        tone.connect(volume).connect(sound.destination);
        tone.start(from);
        tone.stop(from + 0.22);
    });
}

export function useRing(isRinging: boolean) {
    const sound = useRef<AudioContext>(undefined);
    const [isReady, setIsReady] = useState(false);
    const canRing = typeof window.AudioContext === 'function';

    const turnOn = useCallback(() => {
        if (typeof window.AudioContext !== 'function') {
            return;
        }

        sound.current ??= new AudioContext();
        // A phone that slept stops it: every press starts it again.
        void sound.current.resume().then(
            () => setIsReady(true),
            () => undefined,
        );
    }, []);

    useEffect(() => {
        document.addEventListener('pointerup', turnOn);
        document.addEventListener('keyup', turnOn);

        return () => {
            document.removeEventListener('pointerup', turnOn);
            document.removeEventListener('keyup', turnOn);
        };
    }, [turnOn]);

    useEffect(
        () => () => {
            void sound.current?.close();
            sound.current = undefined;
        },
        [],
    );

    useEffect(() => {
        if (!isRinging || !isReady) {
            return;
        }

        const ring = () => {
            if (sound.current?.state === 'running') {
                twoTones(sound.current);
            }
        };
        ring();
        const again = window.setInterval(ring, AGAIN_MS);

        return () => window.clearInterval(again);
    }, [isRinging, isReady]);

    return { canRing, isReady, turnOn };
}
