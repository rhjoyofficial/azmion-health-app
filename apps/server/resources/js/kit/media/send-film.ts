// A film on its way to the server in pieces, with going on after a break (plan-WP-23 decision 1). No React here:
// film-upload.tsx draws the steps this file tells.
//
// 1. `open`: the server opens an upload, or gives the one that is open for a film of this size.
// 2. What is there already is read from the chosen file and compared: another code means another film.
// 3. The missing pieces go one after the other. A line that breaks, a server that restarts and a full store are waited
//    for; only an answer that will be the same the next time ends the upload.
// 4. `complete`. A piece the server misses then is sent once more.
//
// The name of the file goes nowhere: it can name a person or an illness.
import { noteStatus, requestJson, xsrfToken } from '@/kit/admin/request-json';
import type { JsonResult } from '@/kit/admin/request-json';
import { SIGNED_OUT_EVENT, workWithoutVisit } from '@/lib/page-activity';
import type {
    FilmStatus,
    FilmUploadState,
    FilmUploadUrls,
} from '@/types/console-videos';
import { rest } from './rest';

export type FilmExtension = 'mp4' | 'mov';

/** `line`: no connection. `later`: the server has no room, or it does not work for a moment. */
export type FilmWait = 'line' | 'later';

export type FilmStep =
    | { kind: 'checking' }
    | { kind: 'sending'; bytes: number }
    /** `bytes` null: nothing is known yet about what is there. */
    | { kind: 'waiting'; why: FilmWait; bytes: number | null };

/** What is there of a film, and until when it may go on. */
export type FilmThere = NonNullable<FilmStatus['uploaded']> & {
    /** The piece that is sent now or next: it can arrive though the page has given it up. */
    onItsWay?: number;
};

/** Another video, whose film is on its way. */
export type OtherVideo = { title: string; href: string };

/** The end of an upload that will not come right by waiting. `code` is a problem code of the server, or one of ours. */
export class FilmStopped extends Error {
    constructor(
        readonly code: string,
        /** The words of the server, when it sent some. */
        readonly words: string | null = null,
        /** The same file can work the next time. */
        readonly canRetry = false,
        /** `upload_running`: the video that film belongs to. `more_has_arrived`: what is there. */
        readonly facts: { running?: OtherVideo; there?: FilmThere } = {},
    ) {
        super(code);
        this.name = 'FilmStopped';
    }
}

export type FilmPromises = {
    wordingVersion: string;
    given: Record<string, boolean>;
};

export type SendFilmOptions = {
    urls: FilmUploadUrls;
    extension: FilmExtension;
    promises?: FilmPromises;
    signal: AbortSignal;
    onStep: (step: FilmStep) => void;
    onThere: (there: FilmThere) => void;
    /**
     * The server has not heard yet that the film before this one was stopped. It is told before this one opens, with what the page
     * believed to be there. Null: nothing has to be told.
     */
    stopFirst?: number | null;
    onStopHeard?: () => void;
    /** "It is whole" goes between two writes of the page. Each try takes a turn: a line that is down for hours holds nobody up. */
    inTurn?: <T>(work: () => Promise<T>) => Promise<T>;
};

const ANSWER_MS = 60_000;
/** A line that moves no byte for so long is dead, though the browser does not say so. */
const STALL_MS = 45_000;
/** The whole piece is there; the server writes it into its store. */
const STORING_MS = 120_000;
const ROOM_MS = 60_000;
const TOO_MANY_MS = 30_000;
const LONGEST_PAUSE_MS = 30_000;
/** A piece that arrives broken again and again, or a server that answers nothing but errors. */
const BROKEN_TRIES = 3;
const SERVER_TRIES = 10;

type Answer = {
    status: number;
    code: string | null;
    words: string | null;
    retryAfter: number | null;
};

/** MP4 or MOV by the ending, or by the kind the phone gives when the name has none. Null: the server would refuse it. */
export function filmExtension(file: File): FilmExtension | '3gp' | null {
    const ending = /\.([a-z0-9]+)$/i.exec(file.name)?.[1]?.toLowerCase();

    if (ending === 'mp4' || ending === 'mov') {
        return ending;
    }

    if (
        ending === '3gp' ||
        ending === '3g2' ||
        /^video\/3gpp2?$/.test(file.type)
    ) {
        return '3gp';
    }

    if (ending !== undefined) {
        return null;
    }

    return (
        (
            { 'video/mp4': 'mp4', 'video/quicktime': 'mov' } as Record<
                string,
                FilmExtension | undefined
            >
        )[file.type] ?? null
    );
}

/**
 * Sends the film, or throws: FilmStopped, or the reason of the signal. When the session of this page is over nothing more is
 * sent; what is there stays there, and the same file goes on after a new sign-in.
 */
export async function sendFilm(
    file: File,
    options: SendFilmOptions,
): Promise<void> {
    const session = new AbortController();
    const signedOut = () =>
        session.abort(new FilmStopped('signed_out', null, true));
    const stop = () => session.abort(options.signal.reason);
    options.signal.throwIfAborted();
    options.signal.addEventListener('abort', stop);
    window.addEventListener(SIGNED_OUT_EVENT, signedOut);

    try {
        await sendAll(file, { ...options, signal: session.signal });
    } finally {
        options.signal.removeEventListener('abort', stop);
        window.removeEventListener(SIGNED_OUT_EVENT, signedOut);
    }
}

async function sendAll(file: File, options: SendFilmOptions): Promise<void> {
    options.onStep({ kind: 'checking' });

    const { stopFirst = null } = options;

    if (stopFirst !== null) {
        const result = await patiently(options, null, () =>
            call<null>(options.urls.state, 'DELETE', options.signal, {
                arrived_bytes: stopFirst,
            }),
        );

        // A refusal is an answer as well, and it would be the same the next time.
        if (result.status !== 401 && result.status !== 419) {
            options.onStopHeard?.();
        }

        if (!result.ok) {
            throw stopped(result);
        }
    }

    let state = await open(file, options);

    for (let round = 1; ; round += 1) {
        // Before anything is compared: "Cancel" can be pressed in that time, and another tab may have sent a lot.
        options.onThere(thereOf(state, missingOf(state)[0]));
        await compare(file, state, options);
        await sendMissing(file, state, options);

        if ((await complete(file, options)) === 'whole') {
            return;
        }

        if (round === BROKEN_TRIES) {
            throw new FilmStopped('pieces_missing', null, true);
        }
        state = await stateNow(options);
    }
}

/**
 * A stop does not end this call, it only ends what comes after it: the server would open the upload all the same, and the word that
 * it was stopped has to come behind that.
 */
async function open(
    file: File,
    options: SendFilmOptions,
): Promise<FilmUploadState> {
    const toItsEnd = new AbortController().signal;
    const result = await patiently(options, null, async () => {
        const answer = await call<FilmUploadState>(
            options.urls.open,
            'POST',
            toItsEnd,
            {
                size_bytes: file.size,
                extension: options.extension,
                ...(options.promises
                    ? {
                          promises: options.promises.given,
                          wording_version: options.promises.wordingVersion,
                      }
                    : {}),
            },
        );

        // No new film is taken now. Nothing is on its way yet, so nobody waits here for hours.
        if (!answer.ok && answer.code === 'storage_low') {
            throw new FilmStopped('storage_low', answer.message, true);
        }

        return answer;
    });

    if (result.ok) {
        return result.data;
    }

    if (result.code === 'upload_running') {
        // A film of another size: one of this video, or one of another video of this person.
        const own = await call<FilmUploadState>(
            options.urls.state,
            'GET',
            options.signal,
        );
        throw own.ok ? new FilmStopped('other_film') : stopped(result);
    }

    throw stopped(result);
}

/** What became of a stop. `whole`: the film had arrived already. `unheard`: no answer, so it has to be told before the next film. */
export type StopEnd =
    | { kind: 'stopped' | 'whole' | 'unheard' | 'colleague' }
    /** Nothing was thrown away: more is there than the page believed. */
    | { kind: 'more'; there: FilmThere };

/** Tells the server once that the film is thrown away, of which the page believes so many bytes to be there. */
export async function stopFilm(
    { state }: FilmUploadUrls,
    believed: number,
): Promise<StopEnd> {
    try {
        const result = await call<null>(
            state,
            'DELETE',
            new AbortController().signal,
            { arrived_bytes: believed },
        );

        if (result.ok) {
            return { kind: 'stopped' };
        }
        const { there } = stopped(result).facts;

        if (there !== undefined) {
            return { kind: 'more', there };
        }

        if (result.code === 'video_state_changed') {
            return { kind: 'whole' };
        }

        if (result.code === 'upload_of_somebody_else') {
            return { kind: 'colleague' };
        }

        // Another refusal: there is no film of this person here.
        return {
            kind:
                [0, 401, 419, 429].includes(result.status) ||
                result.status >= 500
                    ? 'unheard'
                    : 'stopped',
        };
    } catch {
        return { kind: 'unheard' };
    }
}

async function stateNow(options: SendFilmOptions): Promise<FilmUploadState> {
    const result = await patiently(options, null, () =>
        call<FilmUploadState>(options.urls.state, 'GET', options.signal),
    );

    if (result.ok) {
        return result.data;
    }

    throw result.status === 404
        ? new FilmStopped('upload_stopped', null, true)
        : stopped(result);
}

/** Reads the pieces the server has from the chosen file, and ends when it is another film. */
async function compare(
    file: File,
    state: FilmUploadState,
    options: SendFilmOptions,
): Promise<void> {
    if (state.sizeBytes !== file.size) {
        throw new FilmStopped('other_film');
    }
    options.onStep({ kind: 'checking' });

    for (const piece of state.arrived) {
        const own = await sha256(await read(file, state, piece.number));
        options.signal.throwIfAborted();

        if (own !== piece.sha256) {
            throw new FilmStopped('other_film');
        }
    }
}

async function sendMissing(
    file: File,
    state: FilmUploadState,
    options: SendFilmOptions,
): Promise<void> {
    const missing = missingOf(state);
    let done = thereOf(state).bytes;

    for (const [at, number] of missing.entries()) {
        const bytes = await read(file, state, number);
        const code = await sha256(bytes);
        options.signal.throwIfAborted();

        if (
            (await sendPiece(number, bytes, code, done, state, options)) ===
            'whole'
        ) {
            return;
        }
        done += bytes.byteLength;
        options.onThere({ ...thereOf(state, missing[at + 1]), bytes: done });
    }
}

const missingOf = (state: FilmUploadState): number[] => {
    const there = new Set(state.arrived.map((piece) => piece.number));

    return Array.from({ length: state.pieces }, (_, at) => at + 1).filter(
        (number) => !there.has(number),
    );
};

/** `next`: the number of the piece that is sent next, when there is one. */
function thereOf(state: FilmUploadState, next?: number): FilmThere {
    const { arrived, expiresAt, pieceBytes, sizeBytes } = state;

    return {
        bytes: arrived.reduce((sum, piece) => sum + piece.sizeBytes, 0),
        ofBytes: sizeBytes,
        until: expiresAt,
        // The server gives an open upload only to the person whose it is now.
        isOwn: true,
        onItsWay:
            next === undefined
                ? 0
                : Math.min(pieceBytes, sizeBytes - (next - 1) * pieceBytes),
    };
}

/** This upload takes nothing any more, but the same film can begin again. */
const isOver = (code: string | null) =>
    code === 'upload_ended' || code === 'upload_stopped';

/** `whole`: another tab has finished this upload meanwhile; complete() says whether that is so. */
async function sendPiece(
    number: number,
    bytes: ArrayBuffer,
    code: string,
    before: number,
    { sizeBytes }: FilmUploadState,
    options: SendFilmOptions,
): Promise<'taken' | 'whole'> {
    for (let broken = 1; ; broken += 1) {
        const answer = await patiently(options, before, async () => {
            options.onStep({ kind: 'sending', bytes: before });
            // Asked before each try: a film alone keeps nobody signed in, only somebody who was at the page in the last hour.
            const work = workWithoutVisit();
            const got = await put(
                options.urls.piece.replace('{number}', String(number)),
                bytes,
                // Another tab can throw this film away and begin one of its own: no piece of this one belongs into that.
                {
                    ...work.headers,
                    'Content-SHA256': code,
                    'Film-Size': String(sizeBytes),
                },
                options.signal,
                (loaded) =>
                    options.onStep({
                        kind: 'sending',
                        bytes: before + Math.min(loaded, bytes.byteLength),
                    }),
            );

            if (got.status === 204) {
                work.taken();
            }

            return got;
        });

        if (answer.status === 204) {
            return 'taken';
        }

        if (answer.code === 'video_state_changed') {
            return 'whole';
        }

        const isBroken =
            answer.code === 'piece_wrong_size' ||
            answer.code === 'piece_wrong_code';

        if (!isBroken || broken === BROKEN_TRIES) {
            throw stopped(answer, isBroken || isOver(answer.code));
        }
    }
}

async function complete(
    file: File,
    options: SendFilmOptions,
): Promise<'whole' | 'missing'> {
    const { inTurn = (work) => work() } = options;
    const result = await patiently(options, file.size, () =>
        inTurn(() => call<null>(options.urls.complete, 'POST', options.signal)),
    );

    if (result.ok) {
        return 'whole';
    }

    if (result.code === 'pieces_missing') {
        return 'missing';
    }

    throw stopped(result, isOver(result.code));
}

/**
 * Asks until there is an answer that means something. A broken line has no end: the doctor may be on the road, and it goes
 * on by itself. A server that answers nothing but errors ends it after a while, and the same file can be sent again.
 */
async function patiently<T extends { status: number }>(
    { signal, onStep }: SendFilmOptions,
    bytes: number | null,
    ask: () => Promise<T>,
): Promise<T> {
    let errors = 0;

    for (let tries = 0; ; tries += 1) {
        const answer = await ask();
        signal.throwIfAborted();
        const code = 'code' in answer ? answer.code : null;
        const backOff = Math.min(1000 * 2 ** tries, LONGEST_PAUSE_MS);
        let why: FilmWait = 'later';
        let pause: number;

        if (answer.status === 0) {
            why = 'line';
            pause = backOff;
            errors = 0;
        } else if (code === 'storage_low') {
            pause = ROOM_MS;
            errors = 0;
        } else if (answer.status === 429) {
            const asked = 'retryAfter' in answer ? answer.retryAfter : null;
            pause = typeof asked === 'number' ? asked * 1000 : TOO_MANY_MS;
        } else if (answer.status >= 500) {
            errors += 1;

            if (errors === SERVER_TRIES) {
                throw new FilmStopped('server', null, true);
            }
            pause = backOff;
        } else {
            return answer;
        }

        onStep({ kind: 'waiting', why, bytes });
        await rest(pause, signal, why === 'line');
    }
}

/** requestJson with an end: a dead line would hold it for ever. A page of the sign-in instead of JSON means: signed out. */
async function call<T>(
    url: string,
    method: 'GET' | 'POST' | 'DELETE',
    signal: AbortSignal,
    body?: Record<string, unknown>,
): Promise<JsonResult<T>> {
    signal.throwIfAborted();
    const limit = new AbortController();
    const stop = () => limit.abort();
    const timer = setTimeout(stop, ANSWER_MS);
    signal.addEventListener('abort', stop);

    try {
        const result = await requestJson<T>(url, {
            method,
            body,
            headers: workWithoutVisit().headers,
            signal: limit.signal,
        });
        signal.throwIfAborted();

        // A page instead of an answer of ours: nobody is signed in here any more.
        if (!result.ok && result.status >= 200 && result.status < 300) {
            throw new FilmStopped('signed_out', null, true);
        }

        return result;
    } finally {
        clearTimeout(timer);
        signal.removeEventListener('abort', stop);
    }
}

/** One piece. XMLHttpRequest and not fetch: only it tells how much of a body has left. */
function put(
    url: string,
    bytes: ArrayBuffer,
    headers: Record<string, string>,
    signal: AbortSignal,
    onProgress: (loaded: number) => void,
): Promise<Answer> {
    signal.throwIfAborted();

    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        let timer: ReturnType<typeof setTimeout>;
        const within = (ms: number) => {
            clearTimeout(timer);
            timer = setTimeout(() => request.abort(), ms);
        };
        const stop = () => request.abort();

        request.upload.addEventListener('progress', (event) => {
            within(STALL_MS);
            onProgress(event.loaded);
        });
        request.upload.addEventListener('load', () => within(STORING_MS));
        // Comes after every end: an answer, a broken line, an abort.
        request.addEventListener('loadend', () => {
            clearTimeout(timer);
            signal.removeEventListener('abort', stop);

            if (signal.aborted) {
                reject(signal.reason);
            } else {
                resolve(pieceAnswer(request, url));
            }
        });
        signal.addEventListener('abort', stop);

        request.open('PUT', url);
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('Content-Type', 'application/octet-stream');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        for (const [name, value] of Object.entries(headers)) {
            request.setRequestHeader(name, value);
        }
        const token = xsrfToken();

        if (token) {
            request.setRequestHeader('X-XSRF-TOKEN', token);
        }
        within(STALL_MS);
        request.send(bytes);
    });
}

function pieceAnswer(request: XMLHttpRequest, url: string): Answer {
    const asked = new URL(url, window.location.href).href;
    let problem: { code?: unknown; detail?: unknown } = {};

    try {
        problem = (JSON.parse(request.responseText) ?? {}) as typeof problem;
    } catch {
        // No JSON: the answer of a server in between, or none.
    }

    // Led away to the sign-in page: whatever that answered is not about the piece.
    const isLedAway =
        request.status !== 0 &&
        request.responseURL !== '' &&
        request.responseURL !== asked;
    const seconds = Number(request.getResponseHeader('Retry-After') ?? '');
    const status = isLedAway ? 401 : request.status;

    if (status !== 0) {
        noteStatus(status);
    }

    return {
        status,
        code: typeof problem.code === 'string' ? problem.code : null,
        words: typeof problem.detail === 'string' ? problem.detail : null,
        retryAfter: seconds > 0 ? seconds : null,
    };
}

function stopped(
    answer: {
        status: number;
        code: string | null;
        words?: string | null;
        message?: string | null;
        facts?: Record<string, unknown>;
    },
    canRetry = false,
): FilmStopped {
    // 419: the token of the page is old. After a new sign-in in another tab the same file goes on.
    if (answer.status === 401 || answer.status === 419) {
        return new FilmStopped('signed_out', null, true);
    }

    // A video that is gone, or an answer of the web server in front: there are no words of ours in it.
    const words = answer.words ?? answer.message ?? null;

    if (answer.status === 404 || answer.code === null || words === null) {
        return new FilmStopped(
            answer.status === 413 ? 'video_too_large' : 'video_state_changed',
        );
    }

    const { arrivedBytes, sizeBytes, expiresAt, running } = answer.facts ?? {};

    return new FilmStopped(answer.code, words, canRetry, {
        ...(answer.code === 'upload_running' && running
            ? { running: running as OtherVideo }
            : {}),
        ...(answer.code === 'more_has_arrived'
            ? {
                  there: {
                      bytes: Number(arrivedBytes),
                      ofBytes: Number(sizeBytes),
                      until: String(expiresAt),
                      isOwn: true,
                  },
              }
            : {}),
    });
}

async function read(
    file: File,
    state: FilmUploadState,
    number: number,
): Promise<ArrayBuffer> {
    const start = (number - 1) * state.pieceBytes;

    try {
        return await file
            .slice(start, Math.min(start + state.pieceBytes, state.sizeBytes))
            .arrayBuffer();
    } catch {
        // The phone moved or deleted the file after it was chosen.
        throw new FilmStopped('unreadable');
    }
}

async function sha256(bytes: ArrayBuffer): Promise<string> {
    const digest = await crypto.subtle.digest('SHA-256', bytes);

    return Array.from(new Uint8Array(digest), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');
}
