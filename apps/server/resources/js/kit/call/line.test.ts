// The second wall of kit/call/line.ts: it sends nothing whose switch stands on off, whatever the page has given it. The kit of the call
// server is a stand-in.
import { beforeEach, expect, it, vi } from 'vite-plus/test';

const me = vi.hoisted(() => ({
    identity: 'me',
    permissions: { canPublish: true, canSubscribe: true },
    trackPublications: new Map(),
    connectionQuality: 'good',
    sent: [] as string[],
    getTrackPublication: (source: string) =>
        me.sent.includes(source) ? {} : undefined,
    publishTrack: async (_track: unknown, { source }: { source: string }) =>
        void me.sent.push(source),
}));

vi.mock('livekit-client', () => ({
    ConnectionQuality: {},
    ConnectionState: { Connected: 'connected' },
    DisconnectReason: {},
    Room: class {
        state = 'connected';
        localParticipant = me;
        remoteParticipants = new Map();
        canPlaybackAudio = true;
        on() {
            return this;
        }
        async connect() {}
        async disconnect() {}
    },
    RoomEvent: {},
    supportsAudioOutputSelection: () => false,
    Track: {
        Kind: { Audio: 'audio' },
        Source: { Microphone: 'microphone', Camera: 'camera' },
        StreamState: {},
    },
}));

import { CallLine } from './line';
import type { Devices } from './line';

const track = () => ({
    mute: async () => undefined,
    unmute: async () => undefined,
});

function line(switches: Pick<Devices, 'soundOn' | 'pictureOn'>) {
    const devices = {
        sound: track(),
        picture: track(),
        ...switches,
    } as unknown as Devices;
    const nothing = () => undefined;

    return {
        devices,
        line: new CallLine(
            { lines: 540, kbps: 900, reconnectSeconds: 20, maxPeople: 6 },
            devices,
            {
                change: nothing,
                published: nothing,
                gone: nothing,
                minute: nothing,
            },
        ),
    };
}

beforeEach(() => {
    me.sent.length = 0;
    vi.stubGlobal('RTCRtpSender', {});
});

it('sends sound and picture when both switches are on', async () => {
    const { line: call } = line({ soundOn: true, pictureOn: true });
    await call.open('wss://x', 't');
    expect(me.sent).toEqual(['microphone', 'camera']);
    await call.close();
});

it('sends nothing whose switch is off, and sends it when somebody switches it on', async () => {
    const { line: call, devices } = line({ soundOn: false, pictureOn: false });
    await call.open('wss://x', 't');
    expect(me.sent).toEqual([]);

    devices.soundOn = true;
    await call.microphone(true);
    expect(me.sent).toEqual(['microphone']);

    devices.pictureOn = true;
    await call.camera(true);
    expect(me.sent).toEqual(['microphone', 'camera']);
    await call.close();
});
