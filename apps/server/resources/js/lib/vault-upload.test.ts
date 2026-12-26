// Sending a paper (plan-WP-18 decisions 9, 11 and 13): nothing twice, a broken line costs one page, a
// refusal about one page keeps the others, and no file name leaves the phone.
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { signedOutAnswers } from '@/kit/test/signed-out';
import { uploadOpened, uploadOriginalKept } from '@/kit/test/vault-pages';
import { PAUSES_MS, UploadBroke, VaultUpload } from './vault-upload';
import type { PaperToSend } from './vault-upload';

const OPEN = '/app/people/p1/vault/uploads';
const page = (words: string) => new Blob([words], { type: 'image/jpeg' });
const [one, two, three] = [page('one'), page('two'), page('three')];
const photos: PaperToSend = {
    pages: [one, two, three],
    fromPdf: false,
    original: null,
    originalBytes: 9_000,
};
const pdf: PaperToSend = {
    ...photos,
    fromPdf: true,
    original: new File(['%PDF'], 'rahim-hiv-report.pdf', {
        type: 'application/pdf',
    }),
};

const json = (body: object, status = 200) =>
    Promise.resolve(
        new Response(JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        }),
    );
const problem = (code: string, status: number) =>
    json({ code, detail: `Words of ${code}.`, status }, status);

/** Every request as "POST pages 2", in order. */
let sent: string[] = [];
/** What the server says to a request; undefined = the usual yes. */
let says: (line: string) => Promise<Response> | undefined = () => undefined;
const bodies: FormData[] = [];
const arrived = vi.fn();
const options = () => ({
    signal: new AbortController().signal,
    onArrived: arrived,
});

beforeEach(() => {
    vi.useFakeTimers();
    sent = [];
    bodies.length = 0;
    arrived.mockClear();
    says = () => undefined;
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string, init: RequestInit) => {
            const form = init.body instanceof FormData ? init.body : null;
            const no = form?.get('page_no');
            const line = [
                init.method,
                url === OPEN ? 'open' : url.split('/').at(-1),
                ...(typeof no === 'string' ? [no] : []),
            ].join(' ');
            sent.push(line);

            if (form) {
                bodies.push(form);
            }

            return (
                says(line) ??
                json(
                    line === 'POST open'
                        ? uploadOpened
                        : line === 'POST original'
                          ? uploadOriginalKept
                          : { page: Number(no) },
                )
            );
        }),
    );
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

async function broke(sending: Promise<string>): Promise<UploadBroke> {
    const caught = sending.then(
        () => null,
        (error: unknown) => error,
    );
    await vi.runAllTimersAsync();
    const error = await caught;
    expect(error).toBeInstanceOf(UploadBroke);

    return error as UploadBroke;
}

describe('sending a paper', () => {
    it('opens the upload, then sends the pages one by one and gives its id', async () => {
        await expect(
            new VaultUpload(OPEN).send(photos, options()),
        ).resolves.toBe('up1');

        expect(sent).toEqual([
            'POST open',
            'POST pages 1',
            'POST pages 2',
            'POST pages 3',
        ]);
        expect(vi.mocked(fetch).mock.calls[0][1]?.body).toBe(
            JSON.stringify({
                page_count: 3,
                from_pdf: false,
                original_bytes: 9_000,
            }),
        );
        expect(arrived.mock.calls).toEqual([[1], [2], [3]]);
    });

    it('sends the PDF after its pages, and no file name of the person', async () => {
        await new VaultUpload(OPEN).send(pdf, options());

        expect(sent.at(-1)).toBe('POST original');
        expect(bodies.map((body) => (body.get('file') as File).name)).toEqual([
            'page.jpg',
            'page.jpg',
            'page.jpg',
            'original.pdf',
        ]);
    });

    it('goes on without the original when the server says no to it: the page of the paper says so', async () => {
        says = (line) =>
            line === 'POST original' ? problem('pdf_not_kept', 422) : undefined;

        await expect(new VaultUpload(OPEN).send(pdf, options())).resolves.toBe(
            'up1',
        );
        expect(sent.filter((line) => line === 'POST original')).toHaveLength(1);
    });

    it.each([
        [
            'a dead line',
            () => Promise.reject(new TypeError('offline')),
            1 + PAUSES_MS.length,
        ],
        [
            'a busy check',
            () => problem('busy_try_again', 503),
            1 + PAUSES_MS.length,
        ],
        ['a used-up limit', () => json({ message: 'Too many.' }, 429), 1],
    ])(
        'stops before the paper is made when the original did not arrive: %s',
        async (_name, no, tries) => {
            const upload = new VaultUpload(OPEN);
            says = (line) => (line === 'POST original' ? no() : undefined);
            const sending = upload
                .send(pdf, options())
                .catch((error: unknown) => error);
            await vi.runAllTimersAsync();

            expect(await sending).toMatchObject({ name: 'OriginalNotArrived' });
            expect(
                sent.filter((line) => line === 'POST original'),
            ).toHaveLength(tries);

            // Again: only the original goes, in the same upload.
            sent = [];
            says = () => undefined;
            await expect(upload.send(pdf, options())).resolves.toBe('up1');
            expect(sent).toEqual(['POST original']);
        },
    );

    it('goes without the original when the person says so, and sends nothing for it', async () => {
        const upload = new VaultUpload(OPEN);
        says = (line) =>
            line === 'POST original'
                ? Promise.reject(new TypeError('offline'))
                : undefined;
        const sending = upload.send(pdf, options()).catch(() => undefined);
        await vi.runAllTimersAsync();
        await sending;

        sent = [];
        upload.goWithoutOriginal();
        await expect(upload.send(pdf, options())).resolves.toBe('up1');
        expect(sent).toEqual([]);
    });

    it.each([
        ['a dead line', () => Promise.reject(new TypeError('offline'))],
        ['a busy server', () => problem('busy_try_again', 503)],
        ['another page on its way', () => problem('one_upload_at_a_time', 429)],
    ])('sends a page again by itself after %s', async (_name, no) => {
        let once = false;
        says = (line) => {
            if (line !== 'POST pages 2' || once) {
                return undefined;
            }

            once = true;

            return no();
        };
        const sending = new VaultUpload(OPEN).send(photos, options());
        await vi.runAllTimersAsync();

        await expect(sending).resolves.toBe('up1');
        expect(sent.slice(1)).toEqual([
            'POST pages 1',
            'POST pages 2',
            'POST pages 2',
            'POST pages 3',
        ]);
    });

    it('names the page that did not arrive, and goes on there the next time', async () => {
        const upload = new VaultUpload(OPEN);
        says = (line) =>
            line === 'POST pages 2'
                ? Promise.reject(new TypeError('offline'))
                : undefined;
        const error = await broke(upload.send(photos, options()));

        expect(error).toMatchObject({ page: 2, words: null, refused: false });

        sent = [];
        says = () => undefined;
        await upload.send(photos, options());
        expect(sent).toEqual(['POST pages 2', 'POST pages 3']);
    });

    it('keeps the other pages when one is refused for its size, and takes a better one', async () => {
        const upload = new VaultUpload(OPEN);
        says = (line) =>
            line === 'POST pages 3'
                ? problem('image_too_small', 422)
                : undefined;
        const error = await broke(upload.send(photos, options()));

        expect(error).toMatchObject({
            page: 3,
            words: 'Words of image_too_small.',
            refused: true,
        });

        sent = [];
        says = () => undefined;
        await upload.send(
            { ...photos, pages: [one, two, page('better')] },
            options(),
        );
        expect(sent).toEqual(['POST pages 3']);
    });

    it('starts a new upload when the old one is closed', async () => {
        const upload = new VaultUpload(OPEN);
        says = (line) =>
            line === 'POST pages 2' ? problem('upload_closed', 409) : undefined;
        expect((await broke(upload.send(photos, options()))).words).toBe(
            'Words of upload_closed.',
        );

        sent = [];
        says = () => undefined;
        await upload.send(photos, options());
        expect(sent).toEqual([
            'POST open',
            'POST pages 1',
            'POST pages 2',
            'POST pages 3',
        ]);
    });

    it('gives the old upload up when the paper is another one now', async () => {
        const upload = new VaultUpload(OPEN);
        says = (line) =>
            line === 'POST pages 3'
                ? problem('image_too_small', 422)
                : undefined;
        await broke(upload.send(photos, options()));

        sent = [];
        says = () => undefined;
        await upload.send({ ...photos, pages: [one, two] }, options());
        expect(sent).toEqual([
            'DELETE up1',
            'POST open',
            'POST pages 1',
            'POST pages 2',
        ]);
    });

    it('opens an upload once only, also on a dead line: each one counts', async () => {
        says = () => Promise.reject(new TypeError('offline'));
        const error = await broke(
            new VaultUpload(OPEN).send(photos, options()),
        );

        expect(error.page).toBeNull();
        expect(sent).toEqual(['POST open']);
    });

    it.each([
        ['a dead line', () => Promise.reject(new TypeError('offline')), true],
        ['a fault of the server', () => json({}, 500), false],
        [
            'a person who is signed out',
            () => json({ message: 'Unauthenticated.' }, 401),
            false,
        ],
    ])(
        'tells a dead line from an answer without words: %s',
        async (_name, no, offline) => {
            says = no;
            const error = await broke(
                new VaultUpload(OPEN).send(photos, options()),
            );

            expect(error).toMatchObject({ words: null, offline });
        },
    );

    describe.each(signedOutAnswers)(
        'when the login has ended, and the answer is %s',
        (_what, over) => {
            const endedAt = (wanted: string) => {
                says = (line) =>
                    line === wanted ? Promise.resolve(over()) : undefined;
            };

            it.each([
                ['the opening', 'POST open', null, []],
                ['a page', 'POST pages 2', 2, [[1]]],
                ['the original', 'POST original', null, [[1], [2], [3]]],
            ] as const)(
                'says so at %s, counts nothing as arrived, and goes on there after a new sign-in',
                async (_name, line, at, pages) => {
                    const upload = new VaultUpload(OPEN);
                    endedAt(line);

                    expect(
                        await broke(upload.send(pdf, options())),
                    ).toMatchObject({ signedOut: true, page: at, words: null });
                    expect(arrived.mock.calls).toEqual(pages);
                    // Trying again by itself cannot help.
                    expect(sent.filter((one) => one === line)).toHaveLength(1);

                    const before = sent.slice(0, -1);
                    sent = [];
                    says = () => undefined;
                    await expect(upload.send(pdf, options())).resolves.toBe(
                        'up1',
                    );
                    expect([...before, ...sent]).toEqual([
                        'POST open',
                        'POST pages 1',
                        'POST pages 2',
                        'POST pages 3',
                        'POST original',
                    ]);
                },
            );

            it('gives the upload up without a word, and starts anew the next time', async () => {
                const upload = new VaultUpload(OPEN);
                await upload.send(photos, options());
                endedAt('DELETE up1');
                upload.abandon();
                await vi.runAllTimersAsync();

                sent = [];
                says = () => undefined;
                await upload.send(photos, options());
                expect(sent[0]).toBe('POST open');
            });
        },
    );

    describe('a page number that has arrived stays as it is on the server, so a picture that may have arrived', () => {
        const lost = (line: string) =>
            line === 'POST pages 2'
                ? Promise.reject(new TypeError('offline'))
                : undefined;
        const anew = [
            'DELETE up1',
            'POST open',
            'POST pages 1',
            'POST pages 2',
            'POST pages 3',
        ];
        const again = async (upload: VaultUpload, paper: PaperToSend) => {
            sent = [];
            says = () => undefined;
            const sending = upload.send(paper, options());
            await vi.runAllTimersAsync();
            await sending;
        };

        it.each([
            ['is changed', [one, page('better'), three]],
            ['changes its place', [one, three, two]],
        ])('starts a new upload when it %s', async (_name, pages) => {
            const upload = new VaultUpload(OPEN);
            says = lost;
            await broke(upload.send(photos, options()));
            await again(upload, { ...photos, pages });

            expect(sent).toEqual(anew);
        });

        it('starts a new upload when it is changed after a stop in the middle of its sending', async () => {
            const stop = new AbortController();
            const upload = new VaultUpload(OPEN);
            says = (line) =>
                line === 'POST pages 2'
                    ? new Promise((_resolve, reject) =>
                          stop.signal.addEventListener('abort', () =>
                              reject(new DOMException('stop', 'AbortError')),
                          ),
                      )
                    : undefined;
            const sending = upload
                .send(photos, { signal: stop.signal, onArrived: arrived })
                .catch((error: unknown) => error);
            await vi.advanceTimersByTimeAsync(0);
            expect(sent.at(-1)).toBe('POST pages 2');
            stop.abort();
            await sending;
            await again(upload, {
                ...photos,
                pages: [one, page('better'), three],
            });

            expect(sent).toEqual(anew);
        });

        it('goes on when nothing was changed, and sends no arrived page twice', async () => {
            const upload = new VaultUpload(OPEN);
            says = lost;
            await broke(upload.send(photos, options()));
            await again(upload, { ...photos, pages: [one, two, three] });

            expect(sent).toEqual(['POST pages 2', 'POST pages 3']);
        });

        it('starts a new upload for another PDF, also when only the PDF itself was on its way', async () => {
            const upload = new VaultUpload(OPEN);
            says = (line) =>
                line === 'POST original'
                    ? Promise.reject(new TypeError('offline'))
                    : undefined;
            const sending = upload.send(pdf, options()).catch(() => undefined);
            await vi.runAllTimersAsync();
            await sending;

            await again(upload, pdf);
            expect(sent).toEqual(['POST original']);

            await again(upload, { ...pdf, original: new Blob(['%PDF 2']) });
            expect(sent).toEqual([...anew, 'POST original']);
        });

        it('is not locked out when giving the old upload up is lost too, and the old page is still being saved', async () => {
            const upload = new VaultUpload(OPEN);
            says = lost;
            await broke(upload.send(photos, options()));

            sent = [];
            let busy = true;
            says = (line) => {
                if (line === 'DELETE up1') {
                    return Promise.reject(new TypeError('offline'));
                }

                if (line === 'POST pages 1' && busy) {
                    busy = false;

                    return problem('one_upload_at_a_time', 429);
                }

                return undefined;
            };
            const sending = upload.send(
                { ...photos, pages: [one, page('better'), three] },
                options(),
            );
            await vi.runAllTimersAsync();

            await expect(sending).resolves.toBe('up1');
            expect(sent).toEqual([
                'DELETE up1',
                'POST open',
                'POST pages 1',
                'POST pages 1',
                'POST pages 2',
                'POST pages 3',
            ]);
        });
    });

    it('stops at once when the person stops it, also between two tries', async () => {
        const stop = new AbortController();
        says = (line) =>
            line === 'POST pages 2'
                ? Promise.reject(new TypeError('offline'))
                : undefined;
        const upload = new VaultUpload(OPEN);
        const sending = upload
            .send(photos, { signal: stop.signal, onArrived: arrived })
            .catch((error: unknown) => error);
        await vi.advanceTimersByTimeAsync(PAUSES_MS[0] / 2);
        stop.abort();
        await vi.runAllTimersAsync();

        expect(await sending).toBe(stop.signal.reason);
        upload.abandon();
        expect(sent).toEqual([
            'POST open',
            'POST pages 1',
            'POST pages 2',
            'DELETE up1',
        ]);
    });
});
