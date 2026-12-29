// A patient picks a PDF: every page becomes one picture, or the file is refused with a reason that has words (plan-WP-18
// decision 7). With the real pdf.js in the real browser. What the engine itself promises is in pdf-viewer.browser.test.tsx.
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import bangla from '@/kit/test/fixtures/pdf/bangla.pdf?url';
import locked from '@/kit/test/fixtures/pdf/locked.pdf?url';
import jbig2 from '@/kit/test/fixtures/pdf/scan-jbig2.pdf?url';
import { w } from '@/kit/test/lang-words';
import { BLACK_BOX, buildPdf } from '@/kit/test/pdf-bytes';
import type { PdfParts } from '@/kit/test/pdf-bytes';
import { PDF_PAGES_PROBLEMS, PdfPagesRefused, pdfPages } from './pdf-pages';
import type { PdfPage } from './pdf-pages';

const RealWorker = window.Worker;
const workers: Worker[] = [];
const ended = new Set<Worker>();
let canvases: HTMLCanvasElement[] = [];

beforeEach(() => {
    workers.length = 0;
    ended.clear();
    canvases = [];

    window.Worker = class extends RealWorker {
        constructor(url: string | URL, options?: WorkerOptions) {
            super(url, options);
            workers.push(this);
        }

        override terminate() {
            ended.add(this);
            super.terminate();
        }
    };

    const create = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation(((
        name: string,
        options?: ElementCreationOptions,
    ) => {
        const element = create(name, options);

        if (element instanceof HTMLCanvasElement) {
            canvases.push(element);
        }

        return element;
    }) as typeof document.createElement);
});

afterEach(() => {
    window.Worker = RealWorker;
    vi.restoreAllMocks();
});

/** The pixels the page still holds. pdf.js keeps a few tiny canvases to measure with. */
const pixelsHeld = () =>
    canvases.reduce((sum, { width, height }) => sum + width * height, 0);
const NEXT_TO_NOTHING = 2_000;

function expectAllGivenBack() {
    expect(ended.size).toBe(workers.length);
    expect(pixelsHeld()).toBeLessThan(NEXT_TO_NOTHING);
}

const file = (parts: PdfParts = {}) => new Blob([buildPdf(parts)]);
const fixture = async (url: string) => (await fetch(url)).blob();
const pagesOf = (count: number) => Array<string>(count).fill(BLACK_BOX);
const patience = () => new AbortController().signal;

async function all(
    pdf: Blob,
    maxPages = 20,
    signal = patience(),
): Promise<PdfPage[]> {
    const pages: PdfPage[] = [];

    for await (const page of pdfPages(pdf, { maxPages, signal })) {
        pages.push(page);
    }

    return pages;
}

async function refusal(work: Promise<unknown>): Promise<PdfPagesRefused> {
    const error = await work.then(
        () => undefined,
        (reason: unknown) => reason,
    );
    expect(error).toBeInstanceOf(PdfPagesRefused);

    return error as PdfPagesRefused;
}

/** How dark a part of the picture is, in shares of its sides: 0 black, 255 white. */
async function light(
    picture: Blob,
    [x, y, width, height]: [number, number, number, number],
): Promise<number> {
    const bitmap = await createImageBitmap(picture);
    const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
    const context = canvas.getContext('2d')!;
    context.drawImage(bitmap, 0, 0);
    const { data } = context.getImageData(
        x * bitmap.width,
        y * bitmap.height,
        width * bitmap.width,
        height * bitmap.height,
    );
    bitmap.close();

    return data.reduce((sum, value) => sum + value, 0) / data.length;
}

async function sides(picture: Blob): Promise<[number, number]> {
    const bitmap = await createImageBitmap(picture);
    const found: [number, number] = [bitmap.width, bitmap.height];
    bitmap.close();

    return found;
}

describe('a usual PDF', () => {
    it('gives every page as one JPEG with a long side of 2000 px, in their order', async () => {
        const pages = await all(
            file({ pages: [BLACK_BOX, '1 g 0 0 1 1 re f', BLACK_BOX] }),
        );

        expect(pages.map(({ page, pages: of }) => [page, of])).toEqual([
            [1, 3],
            [2, 3],
            [3, 3],
        ]);
        for (const { picture } of pages) {
            expect(picture.type).toBe('image/jpeg');
            expect(await sides(picture)).toEqual([1500, 2000]);
        }
        // The black box lies at 1/6 to 5/6 across and 1/8 to 3/8 down; the rest is white, not black.
        const box = [0.2, 0.15, 0.6, 0.2] as const;
        expect(await light(pages[0]!.picture, [...box])).toBeLessThan(75);
        expect(await light(pages[1]!.picture, [...box])).toBeGreaterThan(250);
        expect(
            await light(pages[0]!.picture, [0.2, 0.6, 0.6, 0.3]),
        ).toBeGreaterThan(250);
        expectAllGivenBack();
    });

    it.each([
        ['a scan', jbig2],
        ['Bangla letters that the file carries', bangla],
    ])('draws %s', async (_, url) => {
        const [first] = await all(await fixture(url));

        expect(await light(first!.picture, [0, 0, 1, 0.5])).toBeLessThan(254);
    });

    it('draws a page of any size inside 2000 px', async () => {
        const [wide] = await all(file({ mediaBox: '[0 0 14400 7200]' }));

        expect(await sides(wide!.picture)).toEqual([2000, 1000]);
    });
});

describe('memory', () => {
    it('holds one page at a time: the picture of a page is gone before the next is drawn', async () => {
        const held: number[] = [];

        for await (const { page } of pdfPages(file({ pages: pagesOf(60) }), {
            maxPages: 60,
            signal: patience(),
        })) {
            held.push(pixelsHeld());
            expect(held).toHaveLength(page);
        }

        expect(held).toHaveLength(60);
        expect(Math.max(...held)).toBeLessThan(NEXT_TO_NOTHING);
        expect(workers).toHaveLength(1);
        expectAllGivenBack();
        // Sixty pages in full size: over a second for each on the machines of GitHub. Cut off, it would draw on into the next tests.
    }, 240_000);

    it('draws no page nobody has asked for', async () => {
        const pages = pdfPages(file({ pages: pagesOf(5) }), {
            maxPages: 20,
            signal: patience(),
        });
        await pages.next();
        const drawn = canvases.length;
        await new Promise((resolve) => setTimeout(resolve, 300));

        expect(canvases).toHaveLength(drawn);
        await pages.return(undefined);
        expectAllGivenBack();
    });
});

describe('cancel', () => {
    it('in the middle of a page stops at once and gives everything back', async () => {
        const stop = new AbortController();
        const pages = pdfPages(file({ pages: pagesOf(5) }), {
            maxPages: 20,
            signal: stop.signal,
        });
        await pages.next();
        await pages.next();
        const third = pages.next();
        stop.abort();

        await expect(third).rejects.toMatchObject({ name: 'AbortError' });
        expect((await pages.next()).done).toBe(true);
        expectAllGivenBack();
    });

    it('before the first page opens nothing', async () => {
        await expect(
            all(file(), 20, AbortSignal.abort()),
        ).rejects.toMatchObject({ name: 'AbortError' });

        expect(workers).toHaveLength(0);
    });
});

describe('refused, with a reason that has words', () => {
    it.each(['bn', 'en'] as const)(
        'every reason has its words (%s)',
        (locale) => {
            for (const reason of PDF_PAGES_PROBLEMS) {
                const words = w(locale, `vault_pages.pdf.${reason}`, {
                    max: 20,
                    mb: 20,
                    page: 2,
                });

                expect(words).not.toMatch(/[{}]/);
            }
        },
    );

    it('a file with a password', async () => {
        const refused = await refusal(all(await fixture(locked)));

        expect([refused.reason, refused.values]).toEqual(['locked', {}]);
        expectAllGivenBack();
    });

    it('a file with 60 pages where 20 are allowed: nothing is drawn', async () => {
        const refused = await refusal(all(file({ pages: pagesOf(60) })));

        expect([refused.reason, refused.values]).toEqual([
            'too_many_pages',
            { max: 20 },
        ]);
        expect(canvases).toHaveLength(0);
        expectAllGivenBack();
    });

    it.each([
        ['cut off in the middle', () => buildPdf().slice(0, 300)],
        ['no PDF at all', () => new TextEncoder().encode('<html></html>')],
        ['empty', () => new Uint8Array()],
    ])('a broken file: %s', async (_, bytes) => {
        const refused = await refusal(all(new Blob([bytes()])));

        expect(refused.reason).toBe('broken');
        expectAllGivenBack();
    });

    it('a file above 20 MB, or above the smaller limit of the office, before it is read', async () => {
        const large = { size: 20 * 1024 * 1024 + 1 } as Blob;
        const refused = await refusal(all(large));
        const smaller = await refusal(
            pdfPages({ size: 6 * 1024 * 1024 } as Blob, {
                maxPages: 20,
                maxMb: 5,
                signal: patience(),
            }).next(),
        );

        expect([refused.reason, refused.values]).toEqual([
            'too_large',
            { mb: 20 },
        ]);
        expect(smaller.values).toEqual({ mb: 5 });
        expect(workers).toHaveLength(0);
    });

    const PICTURE = (entries: string) =>
        `<< /Subtype /Image /ColorSpace /DeviceGray /BitsPerComponent 1 /Length 1 ${entries} >>\nstream\nx\nendstream`;
    const HUGE = '/Width 60000 /Height 60000';
    const SMALL =
        '<< /Type /XObject /Subtype /Image /Width 8 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 1 /Length 1 /SMask 11 0 R >>\nstream\nx\nendstream';

    it.each([
        [
            'a picture that would not fit into memory',
            [PICTURE(`/Type /XObject ${HUGE}`)],
        ],
        [
            'the same, with a /Type that says something else',
            [PICTURE(`/Type /Metadata ${HUGE}`)],
        ],
        ['the same, as the mask of a small picture', [SMALL, PICTURE(HUGE)]],
        [
            'a picture that is damaged',
            [
                '<< /Type /XObject /Subtype /Image /Width 400 /Height 400 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /JPXDecode /Length 9 >>\nstream\nnopicture\nendstream',
            ],
        ],
    ])('a page with %s: never a page with a hole', async (_, objects) => {
        const got: number[] = [];
        const refused = await refusal(
            (async () => {
                for await (const { page } of pdfPages(
                    file({
                        pages: [
                            BLACK_BOX,
                            `${BLACK_BOX} q 600 0 0 200 0 0 cm /P Do Q`,
                            BLACK_BOX,
                        ],
                        resources: '/XObject << /P 10 0 R >>',
                        objects,
                    }),
                    { maxPages: 20, signal: patience() },
                )) {
                    got.push(page);
                }
            })(),
        );

        expect(got).toEqual([1]);
        expect([refused.reason, refused.values]).toEqual([
            'page_lost',
            { page: 2 },
        ]);
        expectAllGivenBack();
    });

    it('a page with letters of a font that the file does not carry: they could come out as other letters', async () => {
        const refused = await refusal(
            all(
                file({
                    pages: [
                        BLACK_BOX,
                        'BT /N 40 Tf 100 400 Td (wng 11.2) Tj ET',
                    ],
                    resources: '/Font << /N 10 0 R >>',
                    objects: [
                        '<< /Type /Font /Subtype /TrueType /BaseFont /SutonnyMJ /Encoding /WinAnsiEncoding >>',
                    ],
                }),
            ),
        );

        expect([refused.reason, refused.values]).toEqual([
            'page_letters',
            { page: 2 },
        ]);
        expectAllGivenBack();
    });

    it('a page so narrow that nobody could read its picture', async () => {
        const refused = await refusal(all(file({ mediaBox: '[0 0 60 800]' })));

        expect([refused.reason, refused.values]).toEqual([
            'page_lost',
            { page: 1 },
        ]);
        expectAllGivenBack();
    });
});
