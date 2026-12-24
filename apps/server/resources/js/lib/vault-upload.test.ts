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

    it.each([
        ['a refused PDF', () => problem('pdf_not_kept', 422), 1],
        [
            'a lost PDF',
            () => Promise.reject(new TypeError('offline')),
            1 + PAUSES_MS.length,
        ],
    ])('goes on without the original: %s', async (_name, no, tries) => {
        says = (line) => (line === 'POST original' ? no() : undefined);
        const sending = new VaultUpload(OPEN).send(pdf, options());
        await vi.runAllTimersAsync();

        await expect(sending).resolves.toBe('up1');
        expect(sent.filter((line) => line === 'POST original')).toHaveLength(
            tries,
        );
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
