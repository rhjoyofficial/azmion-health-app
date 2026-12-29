// Only for the tests of the upload field: a server that answers like FilmUploadController (plan-WP-23 decisions 1 and 2), with the
// breaks of a real line. Pieces have 1,000 bytes.
import { vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import type { FilmUploadState } from '@/types/console-videos';

const PIECE = 1000;
export const OTHER_VIDEO = {
    title: 'Salt at home',
    href: '/console/videos/other',
};
const STATUS: Record<string, number> = {
    storage_low: 503,
    doctor_suspended: 403,
    not_a_film: 422,
    kind_not_taken: 422,
    piece_wrong_size: 422,
    piece_wrong_code: 422,
    validation_failed: 422,
};

/** `dead`: no connection. `lost`: done, but the answer never came. `silent`: nothing moves. `slow`: on its way until release(). `sign-in`: led to the sign-in page. Else a problem code or a status. */
export type Trouble = string | number;

type Reply = { status: number; body?: unknown; from?: string };

export function filmFile(fill: string, size: number, name = 'film.mp4'): File {
    // Every piece is another one, so a wrong order would be seen.
    const text = Array.from(
        { length: Math.ceil(size / 10) },
        (_, at) => `${fill}${String(at).padStart(9, '0')}`,
    ).join('');

    return new File([text.slice(0, size)], name, { type: 'video/mp4' });
}

export async function codeOf(bytes: BufferSource): Promise<string> {
    const digest = await crypto.subtle.digest('SHA-256', bytes);

    return Array.from(new Uint8Array(digest), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');
}

export class FakeFilmServer {
    calls: string[] = [];
    /** Every address, header and body that was sent, without the bytes of the film. */
    said: unknown[] = [];
    /** The calls that said nobody was at the page (`X-Dorodi-Poll`). */
    polls: string[] = [];
    /** Pieces the page gave up on their way. */
    aborted: string[] = [];
    openedWith: unknown = null;
    /** As many bytes as the page believed to be there, at each stop. */
    stoppedWith: number[] = [];
    size: number | null = null;
    pieces = new Map<number, { sizeBytes: number; sha256: string }>();
    isWhole = false;
    isOfAnotherVideo = false;
    /** This piece is lost once, before "it is whole". */
    forgets: number | null = null;
    runs = 0;
    private held: (() => void)[] = [];
    private troubles = new Map<string, Trouble[]>();

    /** Lets the pieces arrive that are on their way. */
    release(): void {
        this.held.splice(0).forEach((go) => go());
    }

    next(call: string, ...troubles: Trouble[]): void {
        this.troubles.set(call, troubles);
    }

    async has(file: File, ...numbers: number[]): Promise<void> {
        this.size = file.size;

        for (const number of numbers) {
            const bytes = await file
                .slice((number - 1) * PIECE, number * PIECE)
                .arrayBuffer();
            this.pieces.set(number, {
                sizeBytes: bytes.byteLength,
                sha256: await codeOf(bytes),
            });
        }
    }

    install(): void {
        vi.stubGlobal(
            'fetch',
            async (url: string, init: RequestInit): Promise<Response> => {
                const name =
                    init.method === 'GET'
                        ? 'GET state'
                        : init.method === 'DELETE'
                          ? 'DELETE film'
                          : url.endsWith('/complete')
                            ? 'POST complete'
                            : 'POST open';
                this.said.push(url, init.headers, init.body);
                this.poll(name, init.headers as Record<string, string>);
                const reply = await this.reply(name, () =>
                    this.answer(
                        name,
                        init.body ? JSON.parse(init.body as string) : null,
                    ),
                );

                if (reply === null) {
                    throw new TypeError('Failed to fetch');
                }

                return reply.status === 204
                    ? new Response(null, { status: 204 })
                    : new Response(
                          reply.from ? '<html>' : JSON.stringify(reply.body),
                          { status: reply.status },
                      );
            },
        );
        // eslint-disable-next-line @typescript-eslint/no-this-alias
        const server = this;
        vi.stubGlobal(
            'XMLHttpRequest',
            class extends EventTarget {
                upload = new EventTarget();
                status = 0;
                responseText = '';
                responseURL = '';
                private url = '';
                private headers: Record<string, string> = {};
                private isOver = false;

                open(_method: string, url: string) {
                    this.url = url;
                }

                setRequestHeader(name: string, value: string) {
                    this.headers[name] = value;
                }

                getResponseHeader() {
                    return this.status === 429 ? '7' : null;
                }

                send(bytes: ArrayBuffer) {
                    server.said.push(this.url, this.headers);
                    server.poll(
                        `PUT ${this.url.split('/').pop()}`,
                        this.headers,
                    );
                    void server.piece(this.url, this.headers, bytes).then(
                        (reply) => {
                            if (reply === 'silent') {
                                return;
                            }

                            if (reply !== null) {
                                this.upload.dispatchEvent(
                                    new ProgressEvent('progress', {
                                        loaded: bytes.byteLength,
                                    }),
                                );
                                this.upload.dispatchEvent(new Event('load'));
                                this.status = reply.status;
                                this.responseURL = new URL(
                                    reply.from ?? this.url,
                                    window.location.href,
                                ).href;
                                this.responseText = reply.body
                                    ? JSON.stringify(reply.body)
                                    : '';
                            }
                            this.end();
                        },
                        () => this.end(),
                    );
                }

                abort() {
                    if (!this.isOver) {
                        server.aborted.push(`PUT ${this.url.split('/').pop()}`);
                    }
                    this.status = 0;
                    this.end();
                }

                private end() {
                    if (!this.isOver) {
                        this.isOver = true;
                        this.dispatchEvent(new Event('loadend'));
                    }
                }
            },
        );
    }

    poll(name: string, headers: Record<string, string>): void {
        if (headers['X-Dorodi-Poll'] === '1') {
            this.polls.push(name);
        }
    }

    async piece(
        url: string,
        headers: Record<string, string>,
        bytes: ArrayBuffer,
    ): Promise<Reply | null | 'silent'> {
        const number = Number(url.split('/').pop());
        const name = `PUT ${number}`;

        if (this.troubles.get(name)?.[0] === 'silent') {
            this.troubles.get(name)?.shift();
            this.calls.push(name);

            return 'silent';
        }

        return this.reply(name, async () => {
            const sha256 = await codeOf(bytes);

            if (headers['Content-SHA256'] !== sha256) {
                return problem('piece_wrong_code');
            }
            this.pieces.set(number, { sizeBytes: bytes.byteLength, sha256 });

            return { status: 204 };
        });
    }

    private async reply(
        name: string,
        work: () => Promise<Reply> | Reply,
    ): Promise<Reply | null> {
        this.calls.push(name);
        const trouble = this.troubles.get(name)?.shift();

        if (trouble === undefined) {
            return work();
        }

        if (trouble === 'slow') {
            await new Promise<void>((go) => this.held.push(go));

            return work();
        }

        if (trouble === 'dead') {
            return null;
        }

        if (trouble === 'lost') {
            await work();

            return null;
        }

        if (trouble === 'sign-in') {
            return {
                status: name.startsWith('PUT') ? 405 : 200,
                from: '/console/sign-in',
            };
        }

        return typeof trouble === 'number'
            ? { status: trouble, body: {} }
            : problem(trouble);
    }

    private answer(
        name: string,
        body: { size_bytes: number; arrived_bytes?: number } | null,
    ): Reply {
        if (name === 'GET state') {
            return this.isOfAnotherVideo || this.size === null
                ? { status: 404, body: { code: 'not_found' } }
                : { status: 200, body: this.state() };
        }

        if (name === 'DELETE film') {
            if (this.isWhole) {
                return problem('video_state_changed');
            }
            const known = body?.arrived_bytes;
            const arrived = [...this.pieces.values()].reduce(
                (sum, piece) => sum + piece.sizeBytes,
                0,
            );

            if (known === undefined) {
                return problem('validation_failed');
            }
            this.stoppedWith.push(known);

            if (arrived > known) {
                return problem('more_has_arrived', {
                    arrivedBytes: arrived,
                    sizeBytes: this.size,
                    expiresAt: '2027-01-17T06:00:00Z',
                });
            }
            this.size = null;
            this.pieces.clear();

            return { status: 204 };
        }

        if (name === 'POST open') {
            if (this.size !== null && this.size !== body?.size_bytes) {
                return problem(
                    'upload_running',
                    this.isOfAnotherVideo ? { running: OTHER_VIDEO } : {},
                );
            }
            this.openedWith = body;
            const isNew = this.size === null;
            this.size = body?.size_bytes ?? 0;

            return { status: isNew ? 201 : 200, body: this.state() };
        }

        if (this.forgets !== null) {
            this.pieces.delete(this.forgets);
            this.forgets = null;
        }

        if (!this.isWhole && this.pieces.size < this.state().pieces) {
            return problem('pieces_missing');
        }
        this.runs += this.isWhole ? 0 : 1;
        this.isWhole = true;

        return { status: 204 };
    }

    private state(): FilmUploadState {
        const size = this.size ?? 0;

        return {
            sizeBytes: size,
            pieceBytes: PIECE,
            pieces: Math.ceil(size / PIECE),
            expiresAt: '2027-01-17T06:00:00Z',
            arrived: [...this.pieces]
                .map(([number, piece]) => ({ number, ...piece }))
                .sort((a, b) => a.number - b.number),
        };
    }
}

function problem(code: string, facts: Record<string, unknown> = {}): Reply {
    return {
        status: STATUS[code] ?? 409,
        body: {
            code,
            detail: w('en', `videos_common.problem.${code}`),
            ...facts,
        },
    };
}
