// What the page of a call does by itself: in, out, back after a break, over into a new room. The line and the server are stand-ins; what
// they answer is written in types/calls-pages.d.ts.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CallPlace, CallState } from '@/types/calls-pages';
import { CallRoomStore } from './room-store';

type Device = {
    kind: 'sound' | 'picture';
    facing?: string;
    isStopped: boolean;
    isMuted: boolean;
    stop: () => void;
    mute: () => Promise<void>;
    unmute: () => Promise<void>;
};

const requestJson = vi.hoisted(() => vi.fn());
const talks = vi.hoisted(() => vi.fn());
const lines = vi.hoisted(() => ({
    all: [] as {
        on: {
            change: (view: unknown) => void;
            published: () => void;
            allowed: () => void;
            gone: (why: string) => void;
        };
        hears: boolean[];
        isClosed: boolean;
        tokens: string[];
        microphone: ReturnType<typeof vi.fn>;
        camera: ReturnType<typeof vi.fn>;
        addPicture: ReturnType<typeof vi.fn>;
        devices: { sound: Device | null; picture: Device | null };
    }[],
    /** Every microphone and camera the browser ever gave, also those nobody uses. */
    opened: [] as Device[],
    /** While it is a list, the browser still asks the person: each entry lets one device open. */
    waiting: null as (() => void)[] | null,
    openFails: 0,
    soundFails: null as string | null,
    pictureFails: null as string | null,
}));

vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
vi.mock('@/lib/page-activity', () => ({ talksInACall: talks }));
vi.mock('./line', () => {
    const track = async (kind: Device['kind'], facing?: string) => {
        if (lines.waiting !== null) {
            await new Promise<void>((done) => lines.waiting?.push(done));
        }
        const device: Device = {
            kind,
            facing,
            isStopped: false,
            isMuted: false,
            stop: () => void (device.isStopped = true),
            mute: async () => void (device.isMuted = true),
            unmute: async () => void (device.isMuted = false),
        };
        lines.opened.push(device);

        return device;
    };
    const refuse = (name: string) => Object.assign(new Error(name), { name });

    return {
        CallLine: class {
            hears: boolean[] = [];
            isClosed = false;
            tokens: string[] = [];
            microphone = vi.fn(async () => undefined);
            camera = vi.fn(async () => undefined);
            addPicture = vi.fn(async () => undefined);
            constructor(
                _media: unknown,
                readonly devices: (typeof lines.all)[number]['devices'],
                readonly on: (typeof lines.all)[number]['on'],
            ) {
                lines.all.push(this);
            }
            async open(_url: string, token: string) {
                this.tokens.push(token);

                if (lines.openFails > 0) {
                    lines.openFails -= 1;

                    throw new Error('no way through');
                }
            }
            async close() {
                this.isClosed = true;
            }
            hear(may: boolean) {
                this.hears.push(may);
            }
        },
        openMicrophone: async () => {
            if (lines.soundFails !== null) {
                throw refuse(lines.soundFails);
            }

            return track('sound');
        },
        openCamera: async (_media: unknown, facing: string) => {
            if (lines.pictureFails !== null) {
                throw refuse(lines.pictureFails);
            }

            return track('picture', facing);
        },
        drawable: () => ({ id: 'mine', attach: vi.fn(), detach: vi.fn() }),
        faultOf: (error: Error) =>
            error.name === 'NotAllowedError' ? 'denied' : 'other',
    };
});

const urls = {
    token: '/token',
    state: '/state',
    tried: '/tried',
    published: '/published',
    leave: '/leave',
    numbers: '/numbers',
    messages: '/messages',
    papers: '/papers',
    ringAnswer: '/ring/answer',
    ringDecline: '/ring/decline',
    invitations: null,
    spokenConsent: null,
    withoutRecording: null,
    takeConsentBack: null,
    start: '/start',
    ring: null,
    end: null,
    checklist: null,
    enough: null,
    callAgain: null,
    prescription: null,
    back: '/back',
};

const waiting: CallState = {
    recording: null,
    aiListens: false,
    consentTalk: null,
    now: '2027-01-15T07:00:00Z',
    status: 'waiting',
    isOver: false,
    room: { id: 'room-1', startedAt: null, hearsSince: null, endsAt: null },
    doctorId: 'd1',
    waitsFor: 'doctor',
    people: [],
    me: null,
    ring: null,
    held: null,
    doctor: null,
};

const talking: CallState = {
    ...waiting,
    status: 'in_progress',
    waitsFor: null,
    room: {
        id: 'room-1',
        startedAt: '2027-01-15T07:00:00Z',
        hearsSince: '2027-01-15T07:00:02Z',
        endsAt: '2027-01-15T09:00:00Z',
    },
};

let second = 0;
/** What the server answers now; the clock of the server goes on by itself. */
let server: {
    state: CallState;
    place: Partial<CallPlace>;
    tokenFails: unknown;
};
let stop: () => void = () => undefined;

const ok = (data: unknown) => ({ ok: true, status: 200, data });
const refusal = (
    status: number,
    code: string | null,
    message: string | null,
) => ({
    ok: false,
    status,
    errors: {},
    code,
    message,
});
const asked = (url: string) =>
    requestJson.mock.calls.filter(([address]) => address === url);

function open(mode: 'video' | 'audio' = 'video', startsWithPicture = true) {
    const store = new CallRoomStore(
        {
            urls,
            media: {
                lines: 540,
                kbps: 900,
                reconnectSeconds: 20,
                maxPeople: 6,
                startsWithPicture,
            },
            consult: {
                id: 'c',
                mode,
                startsAt: null,
                opensAt: null,
                isInstant: false,
            },
        },
        server.state,
    );
    stop = store.start();

    return store;
}

beforeEach(() => {
    vi.useFakeTimers();
    second = 0;
    server = { state: waiting, place: {}, tokenFails: null };
    lines.all.length = 0;
    lines.opened.length = 0;
    lines.waiting = null;
    Object.assign(lines, {
        openFails: 0,
        soundFails: null,
        pictureFails: null,
    });
    talks.mockReset();
    requestJson.mockReset();
    requestJson.mockImplementation(async (url: string) => {
        if (url === '/token') {
            return (
                server.tokenFails ??
                ok({
                    url: 'wss://x',
                    token: `t${asked('/token').length}`,
                    place: 'me',
                    session: server.state.room?.id,
                    ...server.place,
                })
            );
        }

        if (url === '/state') {
            second += 1;

            return ok({
                ...server.state,
                now: new Date(
                    Date.parse(waiting.now) + second * 1000,
                ).toISOString(),
            });
        }

        return { ok: true, status: 204, data: null };
    });
    Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: vi.fn() },
    });
});

afterEach(() => {
    stop();
    vi.useRealTimers();
});

describe('coming in', () => {
    it('asks for a place, opens the line, and tells the server so', async () => {
        const store = open();
        await store.join();

        expect(store.snapshot().phase).toBe('inside');
        expect(lines.all).toHaveLength(1);
        expect(asked('/token')[0]?.[1]).toEqual({ body: {} });
        expect(asked('/published')).toHaveLength(1);
    });

    it('hears at once after a reload in the middle of a call: the page knows already that the gate is open', async () => {
        server.state = talking;
        const store = open();
        const answer = requestJson.getMockImplementation()!;
        requestJson.mockImplementation((url: string) =>
            url === '/published' ? new Promise(() => undefined) : answer(url),
        );
        void store.join();
        await vi.advanceTimersByTimeAsync(50);

        expect(store.snapshot().phase).toBe('inside');
        expect(lines.all[0]?.hears).toEqual([true]);
    });

    it('takes nothing from what it knew of another room', async () => {
        server.state = talking;
        server.place = { session: 'room-2' };
        const store = open();
        const answer = requestJson.getMockImplementation()!;
        requestJson.mockImplementation((url: string) =>
            url === '/published' ? new Promise(() => undefined) : answer(url),
        );
        void store.join();
        await vi.advanceTimersByTimeAsync(50);

        expect(store.snapshot().phase).toBe('inside');
        expect(lines.all[0]?.hears).toEqual([]);
    });

    it('asks the server at once when the call server lets us hear, and hears when the state says so too', async () => {
        const store = open();
        await store.join();
        const before = asked('/state').length;
        server.state = talking;
        lines.all[0]?.on.allowed();
        await vi.advanceTimersByTimeAsync(50);

        expect(asked('/state')).toHaveLength(before + 1);
        expect(lines.all[0]?.hears.at(-1)).toBe(true);
    });

    it('does not hear on the word of the call server alone', async () => {
        const store = open();
        await store.join();
        lines.all[0]?.on.allowed();
        await vi.advanceTimersByTimeAsync(50);

        expect(lines.all[0]?.hears).not.toContain(true);
    });

    it('comes in too when "Join" is pressed while the devices are still opening', async () => {
        const store = open();
        const checking = store.openDevices();
        await store.join();
        await checking;
        expect(store.snapshot().phase).toBe('inside');
        expect(asked('/token')).toHaveLength(1);
    });

    it('hears nobody before the server says so, and then at once', async () => {
        const store = open();
        await store.join();
        expect(lines.all[0]?.hears).not.toContain(true);

        server.state = talking;
        await store.ask();
        expect(lines.all[0]?.hears.at(-1)).toBe(true);
    });

    it('does not come in without a microphone, says why, and tells the server that somebody wanted to', async () => {
        lines.soundFails = 'NotAllowedError';
        const store = open();
        await store.join();

        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            mine: { soundFault: 'denied', hasSound: false },
        });
        expect(asked('/token')).toHaveLength(0);
        expect(asked('/tried')[0]?.[1]).toEqual({
            body: { reason: 'no_microphone' },
        });
    });

    it('comes in without a camera', async () => {
        lines.pictureFails = 'NotAllowedError';
        const store = open();
        await store.join();

        expect(store.snapshot()).toMatchObject({
            phase: 'inside',
            mine: { pictureFault: 'denied', pictureOn: false },
        });
        expect(asked('/tried')).toHaveLength(0);
    });

    it('begins without the camera for whoever saves data, and opens it at one press', async () => {
        const store = open('video', false);
        await store.join();
        expect(store.snapshot()).toMatchObject({
            phase: 'inside',
            mine: { hasSound: true, picture: null, pictureOn: false },
        });

        await store.setPicture(true);
        expect(store.snapshot().mine).toMatchObject({
            pictureOn: true,
            picture: { id: 'mine' },
        });
    });

    it('never asks for the camera in a call of sound alone', async () => {
        const store = open('audio');
        await store.join();

        expect(store.snapshot().mine.picture).toBeNull();
        expect(store.snapshot().phase).toBe('inside');
    });

    it('shows the words of the server when it gives no place', async () => {
        server.tokenFails = refusal(
            409,
            'too_early',
            'The waiting room opens at 12:50.',
        );
        const store = open();
        await store.join();

        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            problem: {
                code: 'refused',
                words: 'The waiting room opens at 12:50.',
            },
        });
    });

    it('takes the place over from another device only when somebody says so', async () => {
        server.tokenFails = refusal(
            409,
            'other_device',
            'You are in this call on another device.',
        );
        const store = open();
        await store.join();
        expect(store.snapshot().problem?.code).toBe('other_device');

        server.tokenFails = null;
        await store.join(true);
        expect(asked('/token').at(-1)?.[1]).toEqual({
            body: { take_over: true },
        });
        expect(store.snapshot().phase).toBe('inside');
    });

    it('tries again by itself when the line does not open, and tells the server', async () => {
        lines.openFails = 1;
        const store = open();
        await store.join();
        expect(store.snapshot().phase).toBe('coming_back');
        expect(asked('/tried')[0]?.[1]).toEqual({
            body: { reason: 'no_network' },
        });

        await vi.advanceTimersByTimeAsync(10);
        expect(store.snapshot()).toMatchObject({
            phase: 'inside',
            problem: null,
        });
        expect(lines.all).toHaveLength(2);
    });
});

describe('the question every ten seconds', () => {
    it('counts as activity in the room only', async () => {
        const store = open();
        await store.ask();
        expect(asked('/state').at(-1)?.[1]).toMatchObject({
            headers: { 'X-Dorodi-Poll': '1' },
        });
        expect(talks).not.toHaveBeenCalled();

        await store.join();
        await vi.advanceTimersByTimeAsync(10_000);
        expect(asked('/state').at(-1)?.[1]).toMatchObject({ headers: {} });
        expect(talks).toHaveBeenCalled();
    });

    it('takes the first of two answers when it comes first: a later question does not make it worthless', async () => {
        const store = open();
        await store.join();
        const waits: ((data: CallState) => void)[] = [];
        requestJson.mockImplementation((url: string) =>
            url === '/state'
                ? new Promise((done) =>
                      waits.push((data) => done(ok(data) as never)),
                  )
                : Promise.resolve(ok(null)),
        );
        void store.ask();
        void store.ask();
        waits[0]!({ ...talking, now: '2027-01-15T07:01:00Z' });
        await vi.advanceTimersByTimeAsync(1);
        expect(lines.all[0]?.hears.at(-1)).toBe(true);

        waits[1]!({ ...talking, now: '2027-01-15T07:01:01Z' });
        await vi.advanceTimersByTimeAsync(1);
        expect(store.snapshot().state.now).toBe('2027-01-15T07:01:01Z');
    });

    it('leaves an answer to an earlier question that comes after a later one, also within the same second', async () => {
        const store = open();
        await store.join();
        const waits: ((data: CallState) => void)[] = [];
        requestJson.mockImplementation((url: string) =>
            url === '/state'
                ? new Promise((done) =>
                      waits.push((data) => done(ok(data) as never)),
                  )
                : Promise.resolve(ok(null)),
        );
        void store.ask();
        void store.ask();
        waits[1]!({ ...talking, now: '2027-01-15T07:01:00Z' });
        await vi.advanceTimersByTimeAsync(1);
        waits[0]!({ ...waiting, now: '2027-01-15T07:01:00Z' });
        await vi.advanceTimersByTimeAsync(1);

        expect(lines.all[0]?.hears.at(-1)).toBe(true);
    });

    it('takes no answer that is older than what it knows', async () => {
        const store = open();
        server.state = talking;
        await store.ask();
        requestJson.mockResolvedValueOnce(
            ok({ ...waiting, now: '2027-01-15T06:00:00Z' }),
        );
        await store.ask();

        expect(store.snapshot().state.status).toBe('in_progress');
    });

    it('switches camera and microphone off when the doctor has ended the call', async () => {
        const store = open();
        await store.join();
        expect(lines.opened).toHaveLength(2);
        server.state = {
            ...waiting,
            status: 'ended',
            isOver: true,
            room: null,
        };
        await store.ask();

        expect(store.snapshot().phase).toBe('outside');
        expect(lines.opened.every((one) => one.isStopped)).toBe(true);
        expect(store.snapshot().mine.picture).toBeNull();
    });

    it('switches them off too when it was over before anybody came in', async () => {
        const store = open();
        await store.openDevices();
        server.state = {
            ...waiting,
            status: 'cancelled',
            isOver: true,
            room: null,
        };
        await store.ask();

        expect(lines.opened.every((one) => one.isStopped)).toBe(true);
    });

    it('stops when it is over', async () => {
        const store = open();
        server.state = {
            ...waiting,
            status: 'ended',
            isOver: true,
            room: null,
        };
        await store.ask();
        const before = asked('/state').length;
        await vi.advanceTimersByTimeAsync(60_000);

        expect(asked('/state')).toHaveLength(before);
    });
});

describe('a break', () => {
    const inside = async () => {
        server.state = talking;
        const store = open();
        await store.join();

        return store;
    };

    it('comes back into the same room with a new place', async () => {
        const store = await inside();
        lines.all[0]?.on.gone('lost');
        expect(store.snapshot().phase).toBe('coming_back');
        await vi.advanceTimersByTimeAsync(10);

        expect(store.snapshot().phase).toBe('inside');
        expect(lines.all[1]?.tokens).toEqual(['t2']);
        expect(lines.all[1]?.hears.at(-1)).toBe(true);
    });

    it('goes over into a new room when the server has opened one', async () => {
        const store = await inside();
        server.state = {
            ...talking,
            status: 'interrupted',
            room: {
                id: 'room-2',
                startedAt: talking.now,
                hearsSince: null,
                endsAt: null,
            },
        };
        await store.ask();
        await vi.advanceTimersByTimeAsync(10);

        expect(lines.all[0]?.isClosed).toBe(true);
        expect(lines.all).toHaveLength(2);
        expect(store.snapshot().phase).toBe('inside');
    });

    it('stays out when the server has taken it out and the call is over', async () => {
        const store = await inside();
        server.state = {
            ...waiting,
            status: 'ended',
            isOver: true,
            room: null,
        };
        lines.all[0]?.on.gone('taken_out');
        await vi.advanceTimersByTimeAsync(20_000);

        expect(store.snapshot().phase).toBe('outside');
        expect(lines.all).toHaveLength(1);
    });

    it.each([
        ['the state says so first', 'state'],
        ['the call server says so first', 'line'],
    ])(
        'switches camera and microphone off when the doctor has ended and has to answer, %s',
        async (_name, first) => {
            const store = await inside();
            server.state = { ...talking, status: 'interrupted', room: null };

            if (first === 'line') {
                lines.all[0]?.on.gone('taken_out');
                await vi.advanceTimersByTimeAsync(10);
            } else {
                await store.ask();
            }

            expect(store.snapshot().phase).toBe('outside');
            expect(lines.opened).toHaveLength(2);
            expect(lines.opened.every((one) => one.isStopped)).toBe(true);
        },
    );

    it('keeps them on while a broken line looks for its way back', async () => {
        const store = await inside();
        server.tokenFails = refusal(0, null, null);
        lines.all[0]?.on.gone('lost');
        await vi.advanceTimersByTimeAsync(5_000);

        expect(store.snapshot().phase).toBe('coming_back');
        expect(lines.opened.some((one) => one.isStopped)).toBe(false);
    });

    it('asks for no new place while its own "Leave" is still on the way', async () => {
        const store = await inside();
        const answer = requestJson.getMockImplementation()!;
        let left = () => {};
        requestJson.mockImplementation(async (url: string) => {
            if (url === '/leave') {
                await new Promise<void>((done) => (left = done));
            }

            return answer(url);
        });
        void store.leave();
        const back = store.join();
        await vi.advanceTimersByTimeAsync(1_000);
        expect(store.snapshot().phase).toBe('entering');
        expect(asked('/token')).toHaveLength(1);

        left();
        await vi.advanceTimersByTimeAsync(10);
        await back;
        expect(store.snapshot().phase).toBe('inside');
        expect(asked('/token')).toHaveLength(2);
    });

    it('does not wait for ever for the answer to "Leave"', async () => {
        const store = await inside();
        const answer = requestJson.getMockImplementation()!;
        requestJson.mockImplementation((url: string) =>
            url === '/leave' ? new Promise(() => {}) : answer(url),
        );
        void store.leave();
        void store.join();
        await vi.advanceTimersByTimeAsync(6_000);

        expect(store.snapshot().phase).toBe('inside');
    });

    it('does not fight with another device', async () => {
        const store = await inside();
        lines.all[0]?.on.gone('other_device');
        await vi.advanceTimersByTimeAsync(20_000);

        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            problem: { code: 'other_device' },
        });
        expect(lines.all).toHaveLength(1);
    });

    it('goes on trying by itself when its own tries have used up the places of this minute', async () => {
        const store = await inside();
        server.tokenFails = refusal(429, null, 'Too many tries');
        lines.all[0]?.on.gone('lost');
        await vi.advanceTimersByTimeAsync(20_000);
        expect(store.snapshot().phase).toBe('coming_back');

        server.tokenFails = null;
        await vi.advanceTimersByTimeAsync(5_000);
        expect(store.snapshot().phase).toBe('inside');
    });

    it('says it at once when somebody pressed too often', async () => {
        const store = open();
        server.tokenFails = refusal(429, null, 'Too many tries');
        await store.join();

        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            problem: { code: 'refused', words: 'Too many tries' },
        });
    });

    it('gives up after many tries, and somebody has to press again', async () => {
        const store = await inside();
        server.tokenFails = refusal(0, null, null);
        lines.all[0]?.on.gone('lost');
        await vi.advanceTimersByTimeAsync(5 * 60_000);

        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            problem: { code: 'no_line' },
        });
    });
});

describe('going out', () => {
    it('gives the place and the devices back, and does not come back by itself', async () => {
        server.state = talking;
        const store = open();
        await store.join();
        await store.leave();
        await vi.advanceTimersByTimeAsync(30_000);

        expect(asked('/leave')).toHaveLength(1);
        expect(lines.all[0]?.isClosed).toBe(true);
        expect(lines.all).toHaveLength(1);
        expect(store.snapshot()).toMatchObject({
            phase: 'outside',
            mine: { hasSound: false, picture: null },
        });
    });

    it('answers the bell and comes in with the same press', async () => {
        const store = open();
        await store.answerBell();

        expect(asked('/ring/answer')).toHaveLength(1);
        expect(store.snapshot().phase).toBe('inside');
    });
});

describe('a switch that is pressed while the browser still opens the device', () => {
    /** Cameras and microphones that see or hear somebody now. */
    const live = (kind: Device['kind']) =>
        lines.opened.filter(
            (one) => one.kind === kind && !one.isStopped && !one.isMuted,
        );
    const settle = () => vi.advanceTimersByTimeAsync(0);
    /** The browser gives the next device, or the one that was asked for at this place. */
    const give = async (at = 0) => {
        await settle();
        const [done] = lines.waiting!.splice(at, 1);
        expect(done).toBeDefined();
        done();
        await settle();
    };

    beforeEach(() => {
        lines.waiting = [];
    });

    it('camera off: it is stopped, and nothing of it is sent', async () => {
        const store = open();
        const joining = store.join();
        await give();
        await store.setPicture(false);
        await give();
        await joining;

        expect(live('picture')).toHaveLength(0);
        expect(lines.opened.map((one) => one.isStopped)).toEqual([false, true]);
        expect(store.snapshot().mine).toMatchObject({
            picture: null,
            pictureOn: false,
        });
        expect(lines.all[0].devices.picture).toBeNull();
    });

    it('camera off and on again: one camera is open', async () => {
        const store = open();
        const joining = store.join();
        await give();
        await store.setPicture(false);
        const again = store.setPicture(true);
        await give();
        await give();
        await Promise.all([joining, again]);

        expect(live('picture')).toHaveLength(1);
        expect(lines.all[0].devices.picture).toBe(live('picture')[0]);
        expect(store.snapshot().mine.picture).not.toBeNull();
    });

    it('microphone off: nothing is heard after coming in, until it is switched on', async () => {
        const store = open('audio');
        const joining = store.join();
        await settle();
        await store.setSound(false);
        await give();
        await joining;

        expect(store.snapshot().phase).toBe('inside');
        expect(live('sound')).toHaveLength(0);
        expect(lines.all[0].devices.sound?.isMuted).toBe(true);
    });

    it('microphone off and on again: it is heard', async () => {
        const store = open('audio');
        const joining = store.join();
        await settle();
        await store.setSound(false);
        await store.setSound(true);
        await give();
        await joining;

        expect(live('sound')).toHaveLength(1);
    });

    it.each([
        ['the first comes first', 0],
        ['the second comes first', 1],
    ])(
        'camera on by two presses at once: one light, %s',
        async (_name, first) => {
            const store = open();
            await store.setPicture(false);
            const joining = store.join();
            await give();
            await joining;
            const presses = [store.setPicture(true), store.setPicture(true)];
            await give(first);
            await give();
            await Promise.all(presses);

            expect(live('picture')).toHaveLength(1);
            expect(lines.all[0].devices.picture).toBe(live('picture')[0]);
            expect(lines.all[0].addPicture).toHaveBeenCalledWith(
                live('picture')[0],
            );
        },
    );

    it.each([
        ['the first comes first', 0],
        ['the second comes first', 1],
    ])(
        'the other camera is asked for: that one is open and no other, %s',
        async (_name, first) => {
            const store = open();
            const checking = store.openDevices();
            await give();
            const turning = store.turnCamera();
            await give(first);
            await give();
            await Promise.all([checking, turning]);

            expect(live('picture').map((one) => one.facing)).toEqual([
                'environment',
            ]);
            expect(store.snapshot().mine).toMatchObject({
                facing: 'environment',
                pictureOn: true,
            });
        },
    );

    const both = async (store: CallRoomStore) => {
        const checking = store.openDevices();
        await give();
        await give();
        await checking;
    };

    it.each([
        ['both devices', null, (store: CallRoomStore) => store.openDevices()],
        [
            'the camera alone',
            null,
            (store: CallRoomStore) => store.setPicture(true),
        ],
        [
            'the other camera',
            both,
            (store: CallRoomStore) => store.turnCamera(),
        ],
    ])(
        'the page is left: %s, everything is off',
        async (_name, before, press) => {
            const store = open();
            await before?.(store);
            const pressed = press(store);
            await settle();
            stop();
            while (lines.waiting!.length > 0) {
                await give();
            }
            await pressed;

            expect(lines.opened.length).toBeGreaterThan(0);
            expect(lines.opened.every((one) => one.isStopped)).toBe(true);
        },
    );

    it('the call is left: everything is off, and the next "Join" goes in', async () => {
        const store = open();
        const first = store.join();
        await settle();
        const leaving = store.leave();
        const second = store.join();
        await give();
        await give();
        await give();
        await Promise.all([first, leaving, second]);

        expect(store.snapshot().phase).toBe('inside');
        expect(lines.all).toHaveLength(1);
        expect(live('sound')).toEqual([lines.all[0].devices.sound]);
        expect(live('picture')).toEqual([lines.all[0].devices.picture]);
    });
});

describe('while the gate opens', () => {
    it('asks every second and a half, and every ten seconds again once they hear each other', async () => {
        const store = open();
        await store.join();
        server.state = {
            ...talking,
            waitsFor: 'gate',
            room: { ...talking.room!, hearsSince: null },
        };
        await store.ask();
        const before = asked('/state').length;
        await vi.advanceTimersByTimeAsync(4_600);
        expect(asked('/state').length).toBe(before + 3);

        server.state = talking;
        await vi.advanceTimersByTimeAsync(1_500);
        const after = asked('/state').length;
        await vi.advanceTimersByTimeAsync(4_000);
        expect(asked('/state').length).toBeLessThanOrEqual(after + 1);
    });
});

describe('a write of the doctor', () => {
    it('takes the state of the answer', async () => {
        const store = open();
        requestJson.mockResolvedValueOnce(
            ok({ state: { ...talking, now: '2027-01-15T07:10:00Z' } }),
        );
        await store.act('/start');

        expect(store.snapshot()).toMatchObject({
            isBusy: false,
            state: { status: 'in_progress' },
        });
    });

    it('is not sent twice by a double press', async () => {
        const store = open();
        requestJson.mockResolvedValueOnce(ok({ state: talking }));
        await Promise.all([store.act('/start'), store.act('/start')]);

        expect(asked('/start')).toHaveLength(1);
    });
});

describe('the right to be here is gone', () => {
    it('shuts line and devices at the first "not found", says so, and asks no more', async () => {
        const store = open();
        await store.join();
        const answer = requestJson.getMockImplementation()!;
        requestJson.mockImplementation((url: string) =>
            url === '/state'
                ? Promise.resolve(refusal(404, null, null))
                : answer(url),
        );
        await store.ask();

        expect(store.snapshot()).toMatchObject({
            isShut: true,
            phase: 'outside',
        });
        expect(lines.all[0]?.isClosed).toBe(true);
        expect(lines.opened.every(({ isStopped }) => isStopped)).toBe(true);

        const before = asked('/state').length;
        await vi.advanceTimersByTimeAsync(30_000);
        expect(asked('/state')).toHaveLength(before);
    });

    it.each([0, 401, 419, 500, 503])(
        'stays open when the answer is %i: that says nothing about the right',
        async (status) => {
            const store = open();
            const answer = requestJson.getMockImplementation()!;
            requestJson.mockImplementation((url: string) =>
                url === '/state'
                    ? Promise.resolve(refusal(status, null, null))
                    : answer(url),
            );
            await store.ask();

            expect(store.snapshot().isShut).toBe(false);
        },
    );
});
