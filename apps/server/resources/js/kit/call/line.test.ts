// The second wall of kit/call/line.ts: it sends nothing whose switch stands on off, whatever the page has given it. The kit of the call
// server is a stand-in.
import { beforeEach, expect, it, vi } from 'vite-plus/test';

const me = vi.hoisted(() => ({
    identity: 'me',
    permissions: { canPublish: true, canSubscribe: true },
    trackPublications: new Map(),
    connectionQuality: 'good',
    sent: [] as string[],
    /** What the line listens to, by the name of the event. */
    listens: new Map<string, (...given: unknown[]) => void>(),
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
        on(event: string, listener: (...given: unknown[]) => void) {
            me.listens.set(event, listener);

            return this;
        }
        async connect() {}
        async disconnect() {}
    },
    RoomEvent: { ParticipantPermissionsChanged: 'rights' },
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
    const allowed = vi.fn();
    const published = vi.fn();

    return {
        devices,
        allowed,
        published,
        line: new CallLine(
            {
                lines: 540,
                kbps: 900,
                reconnectSeconds: 20,
                maxPeople: 6,
                startsWithPicture: true,
            },
            devices,
            {
                change: nothing,
                published,
                allowed,
                gone: nothing,
                minute: nothing,
            },
        ),
    };
}

beforeEach(() => {
    me.sent.length = 0;
    me.permissions = { canPublish: true, canSubscribe: true };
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

it('tells the server once that sound and picture are there, not for each of them', async () => {
    const { line: call, published } = line({ soundOn: true, pictureOn: true });
    await call.open('wss://x', 't');
    expect(published).toHaveBeenCalledTimes(1);

    await call.microphone(true);
    expect(published).toHaveBeenCalledTimes(1);
    await call.close();
});

it('says at once when we may hear the others, and not when that is taken away or somebody else is meant', async () => {
    me.permissions = { canPublish: false, canSubscribe: false };
    const { line: call, allowed } = line({ soundOn: true, pictureOn: true });
    await call.open('wss://x', 't');
    const change = (who: unknown) => me.listens.get('rights')?.(undefined, who);
    change(me);
    expect(allowed).not.toHaveBeenCalled();

    me.permissions = { canPublish: true, canSubscribe: true };
    change({ identity: 'somebody else' });
    expect(allowed).not.toHaveBeenCalled();
    change(me);
    expect(allowed).toHaveBeenCalledTimes(1);
    await call.close();
});
