// The way of a film to the server (plan-WP-23 decision 1): a stand-in server that behaves like FilmUploadController, with the
// breaks of a real line. The field that draws it is film-upload.test.tsx.
import { router } from '@inertiajs/react';
import { fireEvent } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { uploadUrls } from '@/kit/test/video-fixtures';
import { ACTIVITY_EVENT, SIGNED_OUT_EVENT } from '@/lib/page-activity';
import { FakeFilmServer, filmFile } from '@/kit/test/film-server';
import { FilmStopped, filmExtension, sendFilm } from './send-film';
import type { FilmStep, FilmThere, SendFilmOptions } from './send-film';

const realTimeout = globalThis.setTimeout;

// oxlint-disable-next-line typescript/unbound-method
const forget = vi.mocked(router.clearHistory);

let server: FakeFilmServer;
let steps: FilmStep[];
let theres: FilmThere[];

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
    fireEvent.keyDown(document.body);
    server = new FakeFilmServer();
    server.install();
    steps = [];
    theres = [];
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

function begin(
    file: File,
    over: Partial<SendFilmOptions> = {},
): Promise<string> {
    return sendFilm(file, {
        urls: uploadUrls(),
        extension: 'mp4',
        signal: new AbortController().signal,
        onStep: (step) => steps.push(step),
        onThere: (there) => theres.push(there),
        ...over,
    }).then(
        () => 'whole',
        (error: unknown) =>
            error instanceof FilmStopped
                ? `${error.code}${error.canRetry ? ' again' : ''}`
                : String(error),
    );
}

/** The clock runs a second at a time until the upload has ended; the reading and the codes get real time between. */
async function send(
    file: File,
    over: Partial<SendFilmOptions> = {},
): Promise<string> {
    let end: string | null = null;
    void begin(file, over).then((result) => {
        end = result;
    });

    while (end === null) {
        await new Promise((resolve) => realTimeout(resolve, 2));
        await vi.advanceTimersByTimeAsync(1000);
    }

    return end;
}

const waits = () =>
    steps.flatMap((step) => (step.kind === 'waiting' ? [step.why] : []));

/** Waits in real time, while the clock of the test stands still. */
async function until(check: () => void): Promise<void> {
    for (let tries = 0; ; tries += 1) {
        try {
            check();

            return;
        } catch (error) {
            if (tries === 500) {
                throw error;
            }
            await new Promise((resolve) => realTimeout(resolve, 5));
        }
    }
}

describe('sendFilm', () => {
    it('sends every piece with its code, says it is whole, and names no file', async () => {
        const file = filmFile('a', 2500, 'Rahima after her operation.mp4');
        const activity = vi.fn();
        window.addEventListener(ACTIVITY_EVENT, activity);
        expect(await send(file)).toBe('whole');
        window.removeEventListener(ACTIVITY_EVENT, activity);

        expect(server.calls).toEqual([
            'POST open',
            'PUT 1',
            'PUT 2',
            'PUT 3',
            'POST complete',
        ]);
        expect(server.openedWith).toEqual({
            size_bytes: 2500,
            extension: 'mp4',
        });
        expect(JSON.stringify(server.said)).not.toContain('Rahima');
        // One for each piece the server has taken: the clock of the page runs no longer than the one of the server.
        expect(activity).toHaveBeenCalledTimes(3);
        expect(theres.map((there) => there.bytes)).toEqual([
            0, 1000, 2000, 2500,
        ]);
    });

    it('sends the promises of a company film', async () => {
        const given = { rights: true, people: true, general: true };
        await send(filmFile('a', 100), {
            promises: { wordingVersion: '2026-12-2', given },
        });
        expect(server.openedWith).toMatchObject({
            promises: given,
            wording_version: '2026-12-2',
        });
    });

    it('goes on after a break with the pieces that are missing', async () => {
        const file = filmFile('a', 2500);
        await server.has(file, 1, 3);
        expect(await send(file)).toBe('whole');
        expect(server.calls).toEqual(['POST open', 'PUT 2', 'POST complete']);
        expect(theres[0]?.bytes).toBe(1500);
    });

    it('tells another film of the same size apart, and sends nothing of it', async () => {
        await server.has(filmFile('a', 2500), 1);
        expect(await send(filmFile('b', 2500))).toBe('other_film');
        expect(server.calls).toEqual(['POST open']);
        // What is there is known before it is compared: "Cancel" in that moment needs a question.
        expect(theres).toMatchObject([{ bytes: 1000, isOwn: true }]);
    });

    it('tells a film of another size apart from a film of another video', async () => {
        await server.has(filmFile('a', 2500), 1);
        expect(await send(filmFile('a', 2400))).toBe('other_film');

        server.isOfAnotherVideo = true;
        expect(await send(filmFile('a', 2400))).toBe('upload_running');
    });

    it('says of each piece which film it is cut from', async () => {
        await send(filmFile('a', 1500));
        expect(
            server.said.filter(
                (said) =>
                    (said as Record<string, string> | null)?.['Film-Size'] ===
                    '1500',
            ),
        ).toHaveLength(2);
    });

    it('waits for the line and goes on by itself', async () => {
        server.next('PUT 2', 'dead', 'dead');
        expect(await send(filmFile('a', 2500))).toBe('whole');
        expect(waits()).toEqual(['line', 'line']);
        expect(server.calls.filter((call) => call === 'PUT 2')).toHaveLength(3);
    });

    it('wakes when the browser says that the line is back', async () => {
        server.next('POST open', 'dead');
        const result = begin(filmFile('a', 100));
        await until(() => expect(waits()).toEqual(['line']));
        // The clock stands still: only the browser ends this wait.
        window.dispatchEvent(new Event('online'));
        expect(await result).toBe('whole');
    });

    it('gives up a piece on which nothing moves any more, and sends it again', async () => {
        server.next('PUT 1', 'silent');
        expect(await send(filmFile('a', 100))).toBe('whole');
        expect(waits()).toEqual(['line']);
    });

    it('takes the piece as sent when only the answer got lost', async () => {
        server.next('PUT 1', 'lost');
        expect(await send(filmFile('a', 1500))).toBe('whole');
        expect(server.pieces.size).toBe(2);
    });

    it('asks again when the answer to "it is whole" got lost', async () => {
        server.next('POST complete', 'lost');
        expect(await send(filmFile('a', 100))).toBe('whole');
        expect(server.runs).toBe(1);
    });

    it('waits while the store has no room, but not with a film that has not begun', async () => {
        server.next('PUT 2', 'storage_low');
        expect(await send(filmFile('a', 2500))).toBe('whole');
        expect(waits()).toEqual(['later']);

        server = new FakeFilmServer();
        server.install();
        server.next('POST open', 'storage_low');
        expect(await send(filmFile('a', 2500))).toBe('storage_low again');
    });

    it('goes on after a restart of the server, and ends when it never works', async () => {
        server.next('PUT 1', 502, 500);
        expect(await send(filmFile('a', 1500))).toBe('whole');
        expect(waits()).toEqual(['later', 'later']);

        server = new FakeFilmServer();
        server.install();
        server.next('PUT 1', ...Array<number>(20).fill(500));
        expect(await send(filmFile('a', 1500))).toBe('server again');
    });

    it('waits as long as the server says after too many calls', async () => {
        server.next('PUT 1', 429);
        const began = Date.now();
        expect(await send(filmFile('a', 100))).toBe('whole');
        expect(Date.now() - began).toBeGreaterThanOrEqual(7000);
    });

    it('sends a broken piece again, three times at most', async () => {
        server.next('PUT 1', 'piece_wrong_code');
        expect(await send(filmFile('a', 100))).toBe('whole');

        server = new FakeFilmServer();
        server.install();
        server.next(
            'PUT 1',
            'piece_wrong_code',
            'piece_wrong_size',
            'piece_wrong_code',
        );
        expect(await send(filmFile('a', 100))).toBe('piece_wrong_code again');
    });

    it('sends what the server misses at the end', async () => {
        const file = filmFile('a', 2500);
        server.forgets = 2;
        expect(await send(file)).toBe('whole');
        expect(server.calls.slice(-4)).toEqual([
            'POST complete',
            'GET state',
            'PUT 2',
            'POST complete',
        ]);
    });

    it.each([401, 419, 'sign-in'] as const)(
        'a piece that is answered with %s makes the browser forget the earlier pages',
        async (answer) => {
            forget.mockClear();
            server.next('PUT 2', answer);
            await send(filmFile('a', 2500));
            expect(forget).toHaveBeenCalled();
        },
    );

    it('is whole when another tab has finished it', async () => {
        server.next('PUT 2', 'video_state_changed');
        server.isWhole = true;
        expect(await send(filmFile('a', 2500))).toBe('whole');
        expect(server.calls).not.toContain('PUT 3');
    });

    it.each([
        ['PUT 1', 'not_a_film', 'not_a_film'],
        ['PUT 1', 'kind_not_taken', 'kind_not_taken'],
        ['PUT 2', 'other_film', 'other_film'],
        ['PUT 2', 'upload_ended', 'upload_ended again'],
        ['PUT 2', 'doctor_suspended', 'doctor_suspended'],
        ['PUT 2', 401, 'signed_out again'],
        ['PUT 2', 419, 'signed_out again'],
        ['PUT 2', 'sign-in', 'signed_out again'],
        ['PUT 2', 404, 'video_state_changed'],
        ['PUT 2', 413, 'video_too_large'],
        ['POST open', 'sign-in', 'signed_out again'],
        ['POST open', 'monthly_limit', 'monthly_limit'],
        ['POST complete', 'upload_ended', 'upload_ended again'],
    ] as const)('ends at %s with %s', async (at, answer, code) => {
        server.next(at, answer);
        expect(await send(filmFile('a', 2500))).toBe(code);
        expect(waits()).toEqual([]);
    });

    it('stops at once when it is told to, also in a wait', async () => {
        const controller = new AbortController();
        server.next('PUT 2', ...Array<string>(50).fill('dead'));
        const result = begin(filmFile('a', 2500), {
            signal: controller.signal,
        });
        await until(() => expect(waits().length).toBeGreaterThan(0));
        controller.abort();
        expect(await result).toContain('Abort');

        const calls = server.calls.length;
        await vi.advanceTimersByTimeAsync(60_000);
        expect(server.calls).toHaveLength(calls);
    });

    it('stops the piece on its way when the session is over, and goes on after a new sign-in', async () => {
        const file = filmFile('a', 2500);
        server.next('PUT 2', 'silent');
        const result = begin(file);
        await until(() => expect(server.calls).toContain('PUT 2'));
        window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
        expect(await result).toBe('signed_out again');
        expect(server.aborted).toEqual(['PUT 2']);

        await vi.advanceTimersByTimeAsync(10 * 60_000);
        expect(server.calls).toEqual(['POST open', 'PUT 1', 'PUT 2']);

        server.calls = [];
        expect(await send(file)).toBe('whole');
        expect(server.calls).toEqual([
            'POST open',
            'PUT 2',
            'PUT 3',
            'POST complete',
        ]);
    });

    it('goes on for hours without a touch, and tells the server that nobody is there', async () => {
        const activity = vi.fn();
        window.addEventListener(ACTIVITY_EVENT, activity);
        await vi.advanceTimersByTimeAsync(60 * 60_000);
        expect(await send(filmFile('a', 2500))).toBe('whole');
        expect(server.polls).toEqual([
            'POST open',
            'PUT 1',
            'PUT 2',
            'PUT 3',
            'POST complete',
        ]);
        expect(activity).not.toHaveBeenCalled();

        // Somebody is back.
        fireEvent.pointerDown(document.body);
        server.isWhole = false;
        server.pieces.clear();
        server.polls = [];
        expect(await send(filmFile('a', 2500))).toBe('whole');
        window.removeEventListener(ACTIVITY_EVENT, activity);
        expect(server.polls).toEqual([]);
        expect(activity).toHaveBeenCalledTimes(3);
    });

    it('says when the phone cannot read the film any more', async () => {
        const file = filmFile('a', 2500);
        vi.spyOn(file, 'slice').mockReturnValue({
            arrayBuffer: () => Promise.reject(new DOMException('gone')),
        } as unknown as Blob);
        expect(await send(file)).toBe('unreadable');
    });
});

describe('filmExtension', () => {
    it.each([
        ['film.mp4', '', 'mp4'],
        ['IMG_0042.MOV', '', 'mov'],
        ['12345', 'video/mp4', 'mp4'],
        ['12345', 'video/quicktime', 'mov'],
        ['old.3gp', 'video/3gpp', '3gp'],
        ['12345', 'video/3gpp', '3gp'],
        ['list.m3u8', 'video/mp4', null],
        ['film.webm', 'video/webm', null],
        ['12345', '', null],
    ])('%s (%s) is %s', (name, type, expected) => {
        expect(filmExtension(new File(['x'], name, { type }))).toBe(expected);
    });
});
