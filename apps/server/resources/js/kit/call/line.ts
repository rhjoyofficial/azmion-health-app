// The line to the call server: everything of LiveKit stands in this one file, and only the pages of a call load it, after they stand
// (kit/call/room.ts). It knows nothing of consults: it opens a place, sends sound and picture when it may, plays the others when it is
// told to, and says what it sees.
//
// How it sends is decision 14 of plan-WP-16: H.264 in one size, "keep the size, drop pictures", no second small version, 32 kbps sound
// with doubled packets. The recorder of WP-16b writes the picture as it comes.
import {
    ConnectionQuality,
    ConnectionState,
    createLocalAudioTrack,
    createLocalVideoTrack,
    DisconnectReason,
    Room,
    RoomEvent,
    supportsAudioOutputSelection,
    Track,
} from 'livekit-client';
import type {
    LocalAudioTrack,
    LocalVideoTrack,
    Participant,
    RemoteParticipant,
    RemoteTrackPublication,
    VideoCaptureOptions,
} from 'livekit-client';
import type { CallMedia, CallMinute } from '@/types/calls-pages';
import { lostOfThousand, NetworkJudge } from './network';
import type { Sample, Verdict } from './network';

const PICTURES_A_SECOND = 24;
const SOUND_BITS = 32_000;

export type Goodbye =
    /** The server took this place away, or the call is over: the state says which. */
    | 'taken_out'
    /** The same person came in with another device. */
    | 'other_device'
    /** The line broke and did not come back. */
    | 'lost';

/** A place in the room as the line sees it. Names and roles come from our own server. */
export type Seen = {
    place: string;
    isSpeaking: boolean;
    /** They send a picture and it is not switched off. */
    sendsPicture: boolean;
    hasSound: boolean;
    isWeak: boolean;
    /** Something to draw; null: nothing comes, or we may not hear them yet. */
    picture: Picture | null;
};

/** What the page may do with a picture. */
export type Picture = {
    id: string;
    attach: (element: HTMLVideoElement) => void;
    detach: (element: HTMLVideoElement) => void;
};

export type LineView = {
    status: 'in' | 'reconnecting' | 'out';
    others: Seen[];
    /** Our own sound reaches the room. */
    isSending: boolean;
    network: Verdict;
    /** The browser plays no sound before a tap. */
    needsTap: boolean;
};

export type Devices = {
    sound: LocalAudioTrack | null;
    picture: LocalVideoTrack | null;
    /** Where the switches of the page stand. Nothing goes into the room against them. */
    soundOn: boolean;
    pictureOn: boolean;
};

export type Fault = 'denied' | 'missing' | 'busy' | 'no_browser' | 'other';

const OUT: LineView = {
    status: 'out',
    others: [],
    isSending: false,
    network: { down: 'on', up: 'on' },
    needsTap: false,
};

/** What went wrong with a camera or a microphone, in five words the page has sentences for. */
export function faultOf(error: unknown): Fault {
    const name = error instanceof Error ? error.name : '';

    if (
        ['NotAllowedError', 'SecurityError', 'PermissionDeniedError'].includes(
            name,
        )
    ) {
        return 'denied';
    }

    if (
        [
            'NotFoundError',
            'DevicesNotFoundError',
            'OverconstrainedError',
        ].includes(name)
    ) {
        return 'missing';
    }

    return ['NotReadableError', 'TrackStartError', 'AbortError'].includes(name)
        ? 'busy'
        : 'other';
}

/** H.264 where the browser can send it, else VP8 (decision 14). */
function pictureCodec(): 'h264' | 'vp8' {
    const codecs = RTCRtpSender.getCapabilities?.('video')?.codecs ?? [];

    return codecs.some(
        ({ mimeType }) => mimeType.toLowerCase() === 'video/h264',
    )
        ? 'h264'
        : 'vp8';
}

function cameraOf(
    media: CallMedia,
    facing: 'user' | 'environment',
): VideoCaptureOptions {
    return {
        facingMode: facing,
        frameRate: PICTURES_A_SECOND,
        resolution: {
            width: Math.round((media.lines * 16) / 9),
            height: media.lines,
            frameRate: PICTURES_A_SECOND,
        },
    };
}

export const openMicrophone = (): Promise<LocalAudioTrack> =>
    createLocalAudioTrack({
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true,
    });

export const openCamera = (
    media: CallMedia,
    facing: 'user' | 'environment' = 'user',
): Promise<LocalVideoTrack> => createLocalVideoTrack(cameraOf(media, facing));

export const drawable = (track: {
    sid?: string;
    mediaStreamTrack: MediaStreamTrack;
    attach: (e: HTMLMediaElement) => HTMLMediaElement;
    detach: (e: HTMLMediaElement) => HTMLMediaElement;
}): Picture => ({
    id: track.sid ?? track.mediaStreamTrack.id,
    attach: (element) => void track.attach(element),
    detach: (element) => void track.detach(element),
});

export class CallLine {
    private readonly room: Room;
    private readonly judge = new NetworkJudge();
    private readonly sounds = new Map<string, HTMLMediaElement>();
    private readonly pictures = new Map<
        string,
        { of: object; picture: Picture }
    >();
    private view: LineView = OUT;
    private mayHear = false;
    private isClosed = false;
    private isPublishing = false;
    private hasMissed = false;
    private clock = 0;
    private last: Sample | null = null;
    private minuteStart: Sample | null = null;

    constructor(
        private readonly media: CallMedia,
        private readonly devices: Devices,
        private readonly on: {
            /** Something of the view is new. */
            change: (view: LineView) => void;
            /** Our own tracks have arrived: the server may look now. */
            published: () => void;
            /** The call server lets us hear the others. That alone plays nothing: the page asks our own server and calls hear(). */
            allowed: () => void;
            gone: (why: Goodbye) => void;
            /** One whole minute of our own numbers. */
            minute: (numbers: Omit<CallMinute, 'minute'>) => void;
        },
    ) {
        this.room = new Room({
            adaptiveStream: false,
            dynacast: false,
            // The devices belong to the page: a new room after a break goes on with the same ones.
            stopLocalTrackOnUnpublish: false,
            disconnectOnPageLeave: true,
            publishDefaults: {
                simulcast: false,
                backupCodec: false,
                videoCodec: pictureCodec(),
                videoEncoding: {
                    maxBitrate: media.kbps * 1000,
                    maxFramerate: PICTURES_A_SECOND,
                },
                degradationPreference: 'maintain-resolution',
                audioPreset: { maxBitrate: SOUND_BITS },
                red: true,
                dtx: true,
            },
        });
        this.follow();
    }

    async open(url: string, token: string): Promise<void> {
        await this.room.connect(url, token, { autoSubscribe: false });

        if (this.isClosed) {
            await this.room.disconnect(false);

            return;
        }
        this.clock = window.setInterval(() => void this.measure(), 1000);
        this.look();
        await this.send();
    }

    /** Gives the place back. The devices stay on: the page switches them off. */
    async close(): Promise<void> {
        this.isClosed = true;
        this.stop();
        await this.room.disconnect(false);
    }

    /** Only our own server says whether the two may hear each other; the call server holds the same rule (decision 8). */
    hear(mayHear: boolean): void {
        if (this.mayHear !== mayHear) {
            this.mayHear = mayHear;
            this.subscribe();
        }
    }

    async microphone(isOn: boolean): Promise<void> {
        const { sound } = this.devices;
        await (isOn ? sound?.unmute() : sound?.mute());
        await this.send();
        this.look();
    }

    async camera(isOn: boolean): Promise<void> {
        const { picture } = this.devices;

        if (isOn) {
            this.judge.switchOn('up');
        }
        await (isOn ? picture?.unmute() : picture?.mute());
        await this.send();
        this.look();
    }

    /** The camera on the other side of the phone. */
    async turn(facing: 'user' | 'environment'): Promise<void> {
        await this.devices.picture?.restartTrack(cameraOf(this.media, facing));
        this.look();
    }

    /** A camera that came later, in the middle of the call. */
    async addPicture(picture: LocalVideoTrack): Promise<void> {
        this.devices.picture = picture;
        this.judge.switchOn('up');
        await this.send();
    }

    /** The pictures of the others are wanted again after a weak time. */
    takePictures(): void {
        this.judge.switchOn('down');
        this.subscribe();
    }

    /** From a tap: a browser plays no sound without one. */
    async startSound(): Promise<void> {
        await this.room.startAudio();
        this.look();
    }

    private follow(): void {
        const look = () => this.look();
        const subscribe = () => this.subscribe();
        this.room
            .on(RoomEvent.ConnectionStateChanged, look)
            .on(RoomEvent.ActiveSpeakersChanged, look)
            .on(RoomEvent.ConnectionQualityChanged, look)
            .on(RoomEvent.TrackMuted, look)
            .on(RoomEvent.TrackUnmuted, look)
            .on(RoomEvent.TrackStreamStateChanged, look)
            .on(RoomEvent.AudioPlaybackStatusChanged, look)
            .on(RoomEvent.LocalTrackPublished, look)
            .on(RoomEvent.ParticipantConnected, look)
            .on(RoomEvent.ParticipantDisconnected, look)
            .on(RoomEvent.TrackPublished, subscribe)
            .on(RoomEvent.TrackUnpublished, look)
            .on(
                RoomEvent.TrackSubscribed,
                (track, _publication, { identity }) => {
                    if (track.kind === Track.Kind.Audio) {
                        this.sounds.set(
                            `${identity} ${track.sid}`,
                            track.attach(),
                        );
                    }
                    look();
                },
            )
            .on(
                RoomEvent.TrackUnsubscribed,
                (track, _publication, { identity }) => {
                    track.detach().forEach((element) => element.remove());
                    this.sounds.delete(`${identity} ${track.sid}`);
                    look();
                },
            )
            .on(RoomEvent.ParticipantPermissionsChanged, (_before, who) => {
                if (who.identity === this.room.localParticipant.identity) {
                    void this.send();
                    subscribe();

                    if (who.permissions?.canSubscribe === true) {
                        this.on.allowed();
                    }
                }
            })
            .on(RoomEvent.Reconnected, () => {
                void this.send();
                subscribe();
            })
            .on(RoomEvent.Disconnected, (reason) => this.wentOut(reason));
    }

    private wentOut(reason?: DisconnectReason): void {
        this.stop();

        if (this.isClosed) {
            return;
        }
        this.isClosed = true;
        this.on.gone(
            reason === DisconnectReason.DUPLICATE_IDENTITY
                ? 'other_device'
                : reason === DisconnectReason.PARTICIPANT_REMOVED ||
                    reason === DisconnectReason.ROOM_DELETED ||
                    reason === DisconnectReason.ROOM_CLOSED
                  ? 'taken_out'
                  : 'lost',
        );
    }

    private stop(): void {
        window.clearInterval(this.clock);
        this.sounds.forEach((element) => element.remove());
        this.sounds.clear();
        this.view = OUT;
    }

    /** Sends what the devices give, as soon as the call server lets us ("Start" pressed and both there). */
    private async send(): Promise<void> {
        const me = this.room.localParticipant;

        if (this.isPublishing) {
            this.hasMissed = true;

            return;
        }

        if (
            this.isClosed ||
            this.room.state !== ConnectionState.Connected ||
            me.permissions?.canPublish !== true
        ) {
            return;
        }
        this.isPublishing = true;
        let isNew = false;

        try {
            for (const [source, kind] of [
                [Track.Source.Microphone, 'sound'],
                [Track.Source.Camera, 'picture'],
            ] as const) {
                // Asked anew for each: the first one took its time, and somebody may have pressed a switch.
                const track = this.devices[kind];
                const isOn =
                    kind === 'sound'
                        ? this.devices.soundOn
                        : this.devices.pictureOn;

                if (
                    track !== null &&
                    isOn &&
                    me.getTrackPublication(source) === undefined
                ) {
                    await me.publishTrack(track, { source });
                    isNew = true;
                }
            }
        } catch {
            // The right was taken back in between, or the line broke: the next right or the next line sends again.
        } finally {
            this.isPublishing = false;
            this.look();

            if (isNew) {
                this.on.published();
            }
        }

        if (this.hasMissed) {
            this.hasMissed = false;
            await this.send();
        }
    }

    private subscribe(): void {
        const may =
            this.mayHear &&
            this.room.localParticipant.permissions?.canSubscribe === true;
        const wantsPicture = this.judge.verdict().down === 'on';

        for (const other of this.room.remoteParticipants.values()) {
            for (const publication of other.trackPublications.values() as IterableIterator<RemoteTrackPublication>) {
                const isWanted =
                    may &&
                    (publication.kind === Track.Kind.Audio || wantsPicture);

                if (publication.isDesired !== isWanted) {
                    publication.setSubscribed(isWanted);
                }
            }
        }
        this.look();
    }

    private look(): void {
        if (this.isClosed) {
            return;
        }
        const { state, localParticipant: me } = this.room;
        this.view = {
            status:
                state === ConnectionState.Connected
                    ? 'in'
                    : state === ConnectionState.Disconnected ||
                        state === ConnectionState.Connecting
                      ? 'out'
                      : 'reconnecting',
            others: [...this.room.remoteParticipants.values()].map((other) =>
                this.seen(other),
            ),
            isSending:
                me.getTrackPublication(Track.Source.Microphone) !== undefined,
            network: this.judge.verdict(),
            needsTap: this.sounds.size > 0 && !this.room.canPlaybackAudio,
        };
        this.on.change(this.view);
    }

    private seen(other: RemoteParticipant): Seen {
        const camera = other.getTrackPublication(Track.Source.Camera);
        const track = camera?.videoTrack;

        return {
            place: other.identity,
            isSpeaking: other.isSpeaking,
            sendsPicture: camera !== undefined && !camera.isMuted,
            hasSound: isHeard(other),
            isWeak: [ConnectionQuality.Poor, ConnectionQuality.Lost].includes(
                other.connectionQuality,
            ),
            picture:
                track === undefined || camera?.isMuted === true
                    ? null
                    : this.picture(other.identity, track),
        };
    }

    /** The same object for the same track, so a page does not attach it anew with every look. */
    private picture(
        place: string,
        track: Parameters<typeof drawable>[0],
    ): Picture {
        const known = this.pictures.get(place);

        if (known?.of === track) {
            return known.picture;
        }
        const picture = drawable(track);
        this.pictures.set(place, { of: track, picture });

        return picture;
    }

    private async measure(): Promise<void> {
        const sample = await this.sample();

        if (this.isClosed) {
            return;
        }
        const before = this.judge.verdict();
        const now = this.judge.take(sample);
        this.last = sample;
        this.countMinute(sample);

        if (before.down === now.down && before.up === now.up) {
            return;
        }

        if (now.up === 'off' && before.up === 'on') {
            await this.devices.picture?.mute();
        }

        if (now.down !== before.down) {
            this.subscribe();
        } else {
            this.look();
        }
    }

    private countMinute(sample: Sample): void {
        const start = this.minuteStart;

        if (start === null || sample.at - start.at > 90_000) {
            this.minuteStart = sample;

            return;
        }

        if (sample.at - start.at < 60_000) {
            return;
        }
        this.minuteStart = sample;
        const { devices, room } = this;
        const quality = room.localParticipant.connectionQuality;
        this.on.minute({
            kbps: Math.round(
                ((sample.receivedBytes -
                    start.receivedBytes +
                    sample.sentBytes -
                    start.sentBytes) *
                    8) /
                    (sample.at - start.at),
            ),
            lost: lostOfThousand(start, sample),
            delay_ms:
                sample.delayMs === null ? null : Math.round(sample.delayMs),
            quality: quality === ConnectionQuality.Unknown ? null : quality,
            video_on: devices.picture !== null && !devices.picture.isMuted,
        });
    }

    private async sample(): Promise<Sample> {
        const sample: Sample = {
            at: performance.now(),
            received: 0,
            receivedLost: 0,
            receivedBytes: 0,
            sentBytes: 0,
            sentLostShare: null,
            delayMs: null,
            isHeldBack: false,
            isPaused: false,
        };
        const me = this.room.localParticipant;
        const mine = [...me.trackPublications.values()].map((one) => one.track);
        const theirs = [...this.room.remoteParticipants.values()].flatMap(
            (one) => [...one.trackPublications.values()],
        );
        sample.isPaused = theirs.some(
            ({ track }) => track?.streamState === Track.StreamState.Paused,
        );
        const reports = await Promise.all(
            [...mine, ...theirs.map((one) => one.track)].map(async (track) => {
                try {
                    return await (
                        track as
                            | {
                                  getRTCStatsReport?: () => Promise<
                                      RTCStatsReport | undefined
                                  >;
                              }
                            | undefined
                    )?.getRTCStatsReport?.();
                } catch {
                    // The track ended while we asked.
                    return undefined;
                }
            }),
        );

        reports.forEach((report) =>
            report?.forEach((row: Record<string, unknown>) =>
                read(sample, row),
            ),
        );

        // A track that ended takes its counters with it: then they begin anew, and nothing was lost.
        return this.last !== null && sample.received < this.last.received
            ? {
                  ...sample,
                  receivedLost: Math.min(
                      sample.receivedLost,
                      this.last.receivedLost,
                  ),
              }
            : sample;
    }
}

function isHeard(who: Participant): boolean {
    const sound = who.getTrackPublication(Track.Source.Microphone);

    return sound !== undefined && !sound.isMuted;
}

const number = (value: unknown): number =>
    typeof value === 'number' ? value : 0;

/** "Keep the size, drop pictures": less than this is no longer a moving face. A line that is only a little too small is not weak. */
const isStarved = (row: Record<string, unknown>): boolean =>
    row.qualityLimitationReason === 'bandwidth' &&
    ((typeof row.framesPerSecond === 'number' && row.framesPerSecond < 8) ||
        (typeof row.targetBitrate === 'number' && row.targetBitrate < 150_000));

function read(sample: Sample, row: Record<string, unknown>): void {
    switch (row.type) {
        case 'inbound-rtp':
            sample.received += number(row.packetsReceived);
            sample.receivedLost += Math.max(0, number(row.packetsLost));
            sample.receivedBytes += number(row.bytesReceived);
            break;
        case 'outbound-rtp':
            sample.sentBytes += number(row.bytesSent);
            sample.isHeldBack ||= isStarved(row);
            break;
        case 'remote-inbound-rtp':
            sample.sentLostShare = Math.max(
                sample.sentLostShare ?? 0,
                number(row.fractionLost),
            );

            if (typeof row.roundTripTime === 'number') {
                sample.delayMs = Math.max(
                    sample.delayMs ?? 0,
                    row.roundTripTime * 1000,
                );
            }
            break;
    }
}

/** Whether the browser lets somebody choose where the sound comes out. */
export const choosesSpeaker = (): boolean => supportsAudioOutputSelection();
