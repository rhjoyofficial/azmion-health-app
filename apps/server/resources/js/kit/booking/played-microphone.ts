// A microphone that is played, for tests only: "Stop" gives a recording of 5,000 bytes. End it with vi.unstubAllGlobals().
import { vi } from 'vite-plus/test';

export class PlayedRecorder extends EventTarget {
    static isTypeSupported = (type: string) => type === 'audio/mp4';
    /** The size of the next recording. */
    static bytes = 5_000;
    state: 'inactive' | 'recording' = 'inactive';
    stream: MediaStream;

    constructor(stream: MediaStream) {
        super();
        this.stream = stream;
    }

    start() {
        this.state = 'recording';
    }

    stop() {
        this.state = 'inactive';
        this.dispatchEvent(
            Object.assign(new Event('dataavailable'), {
                data: new Blob([new Uint8Array(PlayedRecorder.bytes)]),
            }),
        );
        this.dispatchEvent(new Event('stop'));
    }
}

export function playMicrophone(): void {
    PlayedRecorder.bytes = 5_000;
    vi.stubGlobal('MediaRecorder', PlayedRecorder);
    Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: {
            getUserMedia: () =>
                Promise.resolve({ getTracks: () => [{ stop: () => {} }] }),
        },
    });

    // jsdom cannot make an address of a sound.
    if (navigator.userAgent.includes('jsdom')) {
        URL.createObjectURL = () => 'blob:sound';
        URL.revokeObjectURL = () => {};
    }
}
