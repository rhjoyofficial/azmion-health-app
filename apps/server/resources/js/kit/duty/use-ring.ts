// The ring of the duty desk. Two short tones every three seconds while an offer is open. Three higher ones for a dangerous value that
// nobody has taken: five times, and again each time the minutes to take it are over, or a newer value comes. A browser plays nothing
// before the person has pressed something on the page, so the sound begins with the first press, wherever it is, and the page says
// whether it is ready.
import { useCallback, useEffect, useRef, useState } from 'react';

const AGAIN_MS = 3_000;
const MINUTE_MS = 60_000;
const DANGER_ROUNDS = 5;
const OFFER_TONES = [660, 880];
const DANGER_TONES = [1040, 780, 1040];

/** What the ring for a dangerous value is about: when the newest one came, and after how many minutes it rings again. */
export type DangerRing = { newestAt: string; againMinutes: number };

/** The last ring for a dangerous value. It outlives the page: a doctor who comes back to the desk is not rung at anew. */
let last: { newestAt: string; from: number; rounds: number } | undefined;

/** For tests: as after a new page load. */
export function forgetRings(): void {
    last = undefined;
}

/** Counts the round too, so a ring that an offer or a call broke off goes on afterwards. */
function takesRound({ newestAt, againMinutes }: DangerRing): boolean {
    const now = Date.now();

    if (
        last === undefined ||
        newestAt > last.newestAt ||
        now - last.from >= againMinutes * MINUTE_MS
    ) {
        last = { newestAt, from: now, rounds: 0 };
    }

    if (last.rounds >= DANGER_ROUNDS) {
        return false;
    }

    last.rounds += 1;

    return true;
}

function play(sound: AudioContext, tones: number[]): void {
    tones.forEach((height, at) => {
        const after = at * 0.25;
        const tone = sound.createOscillator();
        const volume = sound.createGain();
        const from = sound.currentTime + after;

        tone.frequency.value = height;
        volume.gain.setValueAtTime(0.0001, from);
        volume.gain.exponentialRampToValueAtTime(0.4, from + 0.02);
        volume.gain.exponentialRampToValueAtTime(0.0001, from + 0.2);
        tone.connect(volume).connect(sound.destination);
        tone.start(from);
        tone.stop(from + 0.22);
    });
}

/** An offer rings first: its patient waits at this moment, and the offer runs out. */
export function useRing(isOffered: boolean, danger: DangerRing | null = null) {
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

    const newestAt = danger?.newestAt ?? null;
    const againMinutes = danger?.againMinutes ?? 0;
    useEffect(() => {
        if (!isReady || (!isOffered && newestAt === null)) {
            return;
        }

        const ring = () => {
            if (sound.current?.state !== 'running') {
                return;
            }

            if (isOffered) {
                play(sound.current, OFFER_TONES);
            } else if (
                newestAt !== null &&
                takesRound({ newestAt, againMinutes })
            ) {
                play(sound.current, DANGER_TONES);
            }
        };
        ring();
        const again = window.setInterval(ring, AGAIN_MS);

        return () => window.clearInterval(again);
    }, [isOffered, newestAt, againMinutes, isReady]);

    return { canRing, isReady, turnOn };
}
