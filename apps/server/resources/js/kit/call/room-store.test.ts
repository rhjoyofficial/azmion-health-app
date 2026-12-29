// What the page of a call does by itself: in, out, back after a break, over into a new room. The line and the server are stand-ins; what
// they answer is written in types/calls-pages.d.ts.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CallPlace, CallState } from '@/types/calls-pages';
import { CallRoomStore } from './room-store';

const requestJson = vi.hoisted(() => vi.fn());
const talks = vi.hoisted(() => vi.fn());
const lines = vi.hoisted(() => ({
    all: [] as {
        on: {
            change: (view: unknown) => void;
            published: () => void;
            gone: (why: string) => void;
        };
        hears: boolean[];
        isClosed: boolean;
        tokens: string[];
        microphone: ReturnType<typeof vi.fn>;
        camera: ReturnType<typeof vi.fn>;
    }[],
    openFails: 0,
    soundFails: null as string | null,
    pictureFails: null as string | null,
}));

vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
vi.mock('@/lib/page-activity', () => ({ talksInACall: talks }));
vi.mock('./line', () => {
    const track = () => ({
        stop: vi.fn(),
        mute: vi.fn(async () => undefined),
        unmute: vi.fn(async () => undefined),
    });
    const refuse = (name: string) => Object.assign(new Error(name), { name });

    return {
        CallLine: class {
            hears: boolean[] = [];
            isClosed = false;
            tokens: string[] = [];
            microphone = vi.fn(async () => undefined);
            camera = vi.fn(async () => undefined);
            constructor(
                _media: unknown,
                _devices: unknown,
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

            return track();
        },
        openCamera: async () => {
            if (lines.pictureFails !== null) {
                throw refuse(lines.pictureFails);
            }

            return track();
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
    start: '/start',
    ring: null,
    end: null,
    checklist: null,
    enough: null,
    callAgain: null,
    back: '/back',
};

const waiting: CallState = {
    now: '2027-01-15T07:00:00Z',
    status: 'waiting',
    isOver: false,
    room: { id: 'room-1', startedAt: null, hearsSince: null, endsAt: null },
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

function open(mode: 'video' | 'audio' = 'video') {
    const store = new CallRoomStore(
        {
            urls,
            media: {
                lines: 540,
                kbps: 900,
                reconnectSeconds: 20,
                maxPeople: 6,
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
