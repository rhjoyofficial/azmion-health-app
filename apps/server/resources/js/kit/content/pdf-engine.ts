// The drawing part of the PDF viewer (plan-WP-11 R13) and of the upload of a patient (plan-WP-18 decision 7,
// lib/pdf-pages.ts): the only way to open somebody's PDF. Only this file and, beside it, pdf-letters.ts and
// pdf-reader.ts (the worker) know pdf.js. It is loaded when a document is opened, never with a page: both callers
// import it on demand.
//
// The bytes come from strangers. What keeps them harmless:
// - pdf.js reads them in a worker of our own build, one worker per document, ended with it. There is no
//   second way: when the worker does not start, nothing is read on the page itself.
// - The page gets pixels alone. There is no annotation layer, so a link, a button or a form is a
//   picture of one; scripts are never asked for and their engine is not in our build.
// - No XFA. Letters are drawn as shapes, so a font of the file never reaches the font reader of the
//   browser, and a document looks the same on every computer.
// - The helper files (fonts that every reader must have, letter tables, picture decoders) are asked by
//   name from the closed list below, from our own build. The file cannot name an address.
// - What cannot be drawn whole is an error, never a page with a hole in it: somebody decides on it.
import {
    AnnotationMode,
    OPS,
    PDFWorker,
    VerbosityLevel,
    getDocument,
} from 'pdfjs-dist/legacy/build/pdf.mjs';
import type { DocumentInitParameters } from 'pdfjs-dist/types/src/display/api';
import {
    VISIBLE,
    isOrders,
    newPens,
    textsOf,
    watchLetters,
} from './pdf-letters';
import type { Orders, Pen } from './pdf-letters';
import PdfReader from './pdf-reader?worker';

/** `letters` comes only from a caller that asked for `onlyCertainLetters`. */
export type PdfProblem = 'locked' | 'too_many_pages' | 'broken' | 'letters';

export class PdfRefused extends Error {
    constructor(readonly reason: PdfProblem) {
        super(reason);
        this.name = 'PdfRefused';
    }
}

type OnScreen = {
    /** The place the page may fill at zoom 1, in CSS pixels. */
    width: number;
    zoom: number;
    /** Device pixels per CSS pixel. */
    ratio: number;
};

type AsPicture = {
    /** The longer side of the page, in pixels. */
    longSide: number;
};

export type DrawOptions = (OnScreen | AsPicture) & { signal: AbortSignal };

export type OpenOptions = {
    maxPages: number;
    signal: AbortSignal;
    timeLimitMs?: number;
    /**
     * Refuses a page (`letters`) instead of drawing it with `lettersUncertain`. For a caller where nobody compares the
     * picture with the paper any more.
     */
    onlyCertainLetters?: boolean;
};

export type DrawnPage = {
    canvas: HTMLCanvasElement;
    /** How much of the width the page takes at zoom 1: 1, less for a page much taller than wide. */
    share: number;
    /** A letter may be another one than was written, or missing: its font is not in the file (pdf-letters.ts). */
    lettersUncertain: boolean;
};

export type OpenedPdf = {
    pages: number;
    draw: (page: number, options: DrawOptions) => Promise<DrawnPage>;
    close: () => void;
};

/** Technical limits, not business values: what a small phone can hold (iOS: 16.7 million pixels). */
const MAX_CANVAS_PIXELS = 16_777_216;
const MAX_CANVAS_SIDE = 8192;
/** An A4 page scanned at 600 dpi is 35 million pixels. */
const MAX_IMAGE_PIXELS = 40_000_000;
const MAX_IMAGE_BYTES_DRAWN = 4 * MAX_CANVAS_PIXELS;
/** A page taller than this many times its width gets narrower instead of longer. */
const MAX_TALL = 4;
const TIME_LIMIT_MS = 30_000;

function byName(files: Record<string, string>): Map<string, string> {
    return new Map(
        Object.entries(files).map(([path, url]) => [
            path.slice(path.lastIndexOf('/') + 1),
            url,
        ]),
    );
}

const helpers = new Map<string, Map<string, string>>([
    [
        'cMapUrl',
        byName(
            import.meta.glob<string>('/node_modules/pdfjs-dist/cmaps/*.bcmap', {
                eager: true,
                exhaustive: true,
                import: 'default',
                query: '?url&no-inline',
            }),
        ),
    ],
    [
        'standardFontDataUrl',
        byName(
            import.meta.glob<string>(
                '/node_modules/pdfjs-dist/standard_fonts/*.{pfb,ttf}',
                {
                    eager: true,
                    exhaustive: true,
                    import: 'default',
                    query: '?url&no-inline',
                },
            ),
        ),
    ],
    [
        'wasmUrl',
        // The two picture decoders. Not the script engine (quickjs) that lies in the same folder.
        byName(
            import.meta.glob<string>(
                '/node_modules/pdfjs-dist/wasm/{jbig2,openjpeg}.wasm',
                {
                    eager: true,
                    exhaustive: true,
                    import: 'default',
                    query: '?url&no-inline',
                },
            ),
        ),
    ],
]);

/** pdf.js asks the page for a helper file; a name that is not on the list gets nothing. */
class OwnHelperFiles {
    async fetch({
        kind,
        filename,
    }: {
        kind: string;
        filename: string;
    }): Promise<Uint8Array> {
        const url = helpers.get(kind)?.get(filename);

        if (url === undefined) {
            throw new Error('not a helper file');
        }

        const response = await fetch(url, { redirect: 'error' });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        return new Uint8Array(await response.arrayBuffer());
    }
}

/** The kind of a message of pdf.js that ends a stream with an error. */
const STREAM_ERROR = 5;

/**
 * The letters of a font that are drawings of their own (Type3), as far as pdf.js has no drawing for them: font => names.
 * That alone is no loss: a space that draws nothing arrives in exactly the same way as a letter that broke off.
 */
type EmptyLetters = Map<unknown, Set<unknown>>;

/** Whether these orders write a letter that a person would miss. */
function missesLetter(
    orders: Orders,
    empty: EmptyLetters,
    pens?: Pen[],
): boolean {
    let isMissing = false;

    // To the end, also after a find: the pen must be right for the next part of the page.
    for (const { pen, glyphs } of textsOf(orders, pens)) {
        const names = empty.get(pen.font);
        isMissing ||= glyphs.some(
            ({ operatorListId, unicode }) =>
                names?.has(operatorListId) && VISIBLE.test(unicode),
        );
    }

    return isMissing;
}

/** What pdf.js tells about a stamp, a note or a field of a form. */
type Stamp = {
    id: string;
    rect: number[];
    annotationFlags: number;
    hasAppearance: boolean;
    checkBox?: boolean;
    radioButton?: boolean;
    fieldValue?: unknown;
    exportValue?: unknown;
    buttonValue?: unknown;
};

const HIDDEN = 2;

function mustBeDrawn(stamp: Stamp): boolean {
    const [left, bottom, right, top] = stamp.rect as [
        number,
        number,
        number,
        number,
    ];
    // A box without a tick may have no picture at all.
    const isEmptyBox =
        (stamp.checkBox && stamp.fieldValue !== stamp.exportValue) ||
        (stamp.radioButton && stamp.fieldValue !== stamp.buttonValue);

    return (
        stamp.hasAppearance &&
        !(stamp.annotationFlags & HIDDEN) &&
        !isEmptyBox &&
        right > left &&
        top > bottom
    );
}

/**
 * Listens to what the worker says beside pdf.js, which goes on when a part of a page is lost: it draws the rest and calls
 * the page done. A lost part is an error in the middle of the drawing orders, a picture sent as nothing, words in a font
 * that cannot be read or a letter whose own drawing broke off (pdf.js leaves their place empty), or a stamp or a filled
 * field that never comes.
 *
 * A loss belongs to its page for as long as the document is open. pdf.js keeps the orders of a drawing that was stopped,
 * so the next drawing of that page may hear of no loss again; and a loss may arrive while another page is drawn. Both
 * messages name their page through the question that pdf.js asked for its orders. One that names no page we asked for
 * is a loss of the whole document.
 */
function watchForHoles(port: Worker) {
    const lostPages = new Set<number>();
    const pageOfStream = new Map<unknown, number>();
    const pageOfProxy = new Map<unknown, number>();
    // A font is sent once, so every page that names it later is held against this list.
    const brokenFonts = new Set<unknown>();
    const emptyLetters: EmptyLetters = new Map();
    const pensOfStream = new Map<unknown, Pen[]>();
    const stampsOfPage = new Map<number, Set<unknown>>();
    // Also for a picture that several pages share: it is sent once, so after that no page is trusted.
    let isDocumentLost = false;

    const lose = (page: number | undefined) => {
        if (page === undefined) {
            isDocumentLost = true;
        } else {
            lostPages.add(page);
        }
    };

    const ask = port.postMessage.bind(port) as (
        message: unknown,
        transfer?: Transferable[],
    ) => void;
    port.postMessage = (message: unknown, transfer?: unknown) => {
        const { action, streamId, data } = (message ?? {}) as {
            action?: string;
            streamId?: number;
            data?: { pageIndex: number; pageProxyId: number };
        };

        if (action === 'GetOperatorList' && data) {
            pageOfStream.set(streamId, data.pageIndex + 1);
            pageOfProxy.set(data.pageProxyId, data.pageIndex + 1);
        }

        ask(message, transfer as Transferable[] | undefined);
    };

    const learnFont = (
        font: unknown,
        sent: { error?: string; charProcOperatorList?: Map<string, Orders> },
    ) => {
        const letters = [...(sent.charProcOperatorList ?? [])];
        emptyLetters.set(
            font,
            new Set(
                letters
                    .filter(([, { fnArray }]) => fnArray.length === 0)
                    .map(([name]) => name),
            ),
        );

        if (
            sent.error ||
            letters.some(([, orders]) => missesLetter(orders, emptyLetters))
        ) {
            brokenFonts.add(font);
        }
    };

    const follow = (streamId: unknown, orders: Orders) => {
        const page = pageOfStream.get(streamId);
        const pens = pensOfStream.get(streamId) ?? newPens();
        pensOfStream.set(streamId, pens);

        // pdf.js names here everything a page needs, also the fonts inside its patterns and inside drawn letters.
        const needsBrokenFont = orders.fnArray.some(
            (order, index) =>
                order === OPS.dependency &&
                brokenFonts.has(orders.argsArray[index]![0]),
        );

        if (missesLetter(orders, emptyLetters, pens) || needsBrokenFont) {
            lose(page);
        }

        if (page !== undefined) {
            const stamps = stampsOfPage.get(page) ?? new Set();
            stampsOfPage.set(page, stamps);
            orders.fnArray.forEach((order, index) => {
                if (order === OPS.beginAnnotation) {
                    stamps.add(orders.argsArray[index]![0]);
                }
            });
        }
    };

    port.addEventListener('message', ({ data }: MessageEvent) => {
        const { action, stream, streamId, data: sent, chunk } = data ?? {};

        if (data?.isLoss === true) {
            // From pdf-reader.ts, which hears it as a warning without a page.
            isDocumentLost = true;
        } else if (stream === STREAM_ERROR) {
            lose(pageOfStream.get(streamId));
        } else if (action === 'obj' && sent?.[2] === 'Image' && !sent[3]) {
            lose(pageOfProxy.get(sent[1]));
        } else if (
            action === 'commonobj' &&
            sent?.[1] === 'Image' &&
            !sent[2]
        ) {
            isDocumentLost = true;
        } else if (action === 'commonobj' && sent?.[1] === 'Font') {
            learnFont(sent[0], sent[2]);
        } else if (isOrders(chunk)) {
            follow(streamId, chunk);
        }
    });

    return {
        pageOf: (streamId: unknown) => pageOfStream.get(streamId),
        isWhole: (page: number, stamps: Stamp[]) =>
            !isDocumentLost &&
            !lostPages.has(page) &&
            stamps
                .filter(mustBeDrawn)
                .every(({ id }) => stampsOfPage.get(page)?.has(id)),
    };
}

const OWN_LETTERS = 'Dorodi PDF letters';
let ownLetters: Promise<unknown> | undefined;

/**
 * Lets pdf.js write a missing Latin font with the letters of our own build, so that a page looks the same on every phone.
 * The file has no part in this font. It is fetched for the first page that needs it, once.
 */
async function lendLetters(fonts: object[]): Promise<void> {
    ownLetters ??= (async () => {
        const url = helpers
            .get('standardFontDataUrl')!
            .get('LiberationSans-Regular.ttf')!;
        const letters = new FontFace(OWN_LETTERS, `url("${url}")`);
        document.fonts.add(await letters.load());
    })();

    try {
        await ownLetters;
    } catch (error) {
        ownLetters = undefined;

        throw error;
    }

    for (const font of fonts) {
        // Where pdf.js looks for the name of a font of the computer.
        Object.defineProperty(font, 'systemFontInfo', {
            value: { css: `"${OWN_LETTERS}", sans-serif` },
            configurable: true,
        });
    }
}

const isLocked = (error: unknown) =>
    error instanceof Error && error.name === 'PasswordException';

function stopped(): DOMException {
    return new DOMException('stopped', 'AbortError');
}

/** The answer of `work`, or a refusal after the time limit, or a stop when nobody waits any more. */
function within<T>(
    work: Promise<T>,
    limitMs: number,
    signal: AbortSignal,
): Promise<T> {
    return new Promise<T>((resolve, reject) => {
        const onStop = () => reject(stopped());
        const timer = setTimeout(
            () => reject(new PdfRefused('broken')),
            limitMs,
        );

        if (signal.aborted) {
            onStop();
        }

        signal.addEventListener('abort', onStop, { once: true });
        work.then(resolve, reject).finally(() => {
            clearTimeout(timer);
            signal.removeEventListener('abort', onStop);
        });
    });
}

export async function openPdf(
    bytes: Uint8Array,
    {
        maxPages,
        signal,
        timeLimitMs = TIME_LIMIT_MS,
        onlyCertainLetters = false,
    }: OpenOptions,
): Promise<OpenedPdf> {
    // Our own worker as a port: pdf.js then has no way to fall back to reading on the page itself.
    const port = new PdfReader();
    const holes = watchForHoles(port);
    const letters = watchLetters(port, holes.pageOf);
    // The package's own types say that a port is always empty; its code and its documents take a Worker.
    const worker = new PDFWorker({
        port,
        // How loud the worker is: pdf-reader.ts needs its warnings. The page itself stays quiet, see below.
        verbosity: VerbosityLevel.WARNINGS,
    } as unknown as ConstructorParameters<typeof PDFWorker>[0]);
    const options: DocumentInitParameters = {
        data: bytes,
        worker,
        verbosity: VerbosityLevel.ERRORS,
        BinaryDataFactory: OwnHelperFiles,
        useWorkerFetch: false,
        useSystemFonts: false,
        disableFontFace: true,
        // The name and the letter table of a font, for pdf-letters.ts.
        fontExtraProperties: true,
        disableWorkerRendering: true,
        enableXfa: false,
        stopAtErrors: true,
        maxImageSize: MAX_IMAGE_PIXELS,
        canvasMaxAreaInBytes: MAX_IMAGE_BYTES_DRAWN,
    };
    const loading = getDocument(options);
    let closed = false;

    const close = () => {
        if (closed) {
            return;
        }

        closed = true;
        // The worker first: a file that keeps it busy for ever must not delay the end.
        port.terminate();
        worker.destroy();
        void loading.destroy().catch(() => undefined);
    };

    const failed = new Promise<never>((_, reject) => {
        port.addEventListener('error', () => reject(new PdfRefused('broken')), {
            once: true,
        });
    });
    failed.catch(() => undefined);

    try {
        const pdf = await within(
            Promise.race([loading.promise, failed]),
            timeLimitMs,
            signal,
        );

        if (pdf.numPages > maxPages) {
            throw new PdfRefused('too_many_pages');
        }

        return {
            pages: pdf.numPages,
            close,
            draw: async (number, { signal: stop, ...fit }) => {
                const page = await within(
                    pdf.getPage(number),
                    timeLimitMs,
                    stop,
                );
                const size = page.getViewport({ scale: 1 });

                if (!(size.width > 0 && size.height > 0)) {
                    throw new PdfRefused('broken');
                }

                const share = Math.min(
                    1,
                    (MAX_TALL * size.width) / size.height,
                );
                const wanted =
                    'longSide' in fit
                        ? fit.longSide / Math.max(size.width, size.height)
                        : (fit.width * share * fit.zoom * fit.ratio) /
                          size.width;
                const scale = Math.min(
                    wanted,
                    MAX_CANVAS_SIDE / Math.max(size.width, size.height),
                    Math.sqrt(MAX_CANVAS_PIXELS / (size.width * size.height)),
                );
                const viewport = page.getViewport({ scale });
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.floor(viewport.width));
                canvas.height = Math.max(1, Math.floor(viewport.height));

                const paint = async () => {
                    const task = page.render({
                        canvas,
                        viewport,
                        // Drawn as part of the picture, as a printed page shows them: a filled field or a stamp
                        // that the reviewer does not see would be a lie by leaving out.
                        annotationMode: AnnotationMode.ENABLE,
                    });

                    try {
                        await within(task.promise, timeLimitMs, stop);
                    } catch (error) {
                        task.cancel();

                        throw error;
                    }
                };
                const fontOf = (name: string) =>
                    page.commonObjs.get(name) as { missingFile?: boolean };

                try {
                    await paint();

                    const stamps = await within(
                        page.getAnnotations(),
                        timeLimitMs,
                        stop,
                    );

                    if (!holes.isWhole(number, stamps)) {
                        throw new PdfRefused('broken');
                    }

                    const { areCertain, toLend } = letters.judge(
                        number,
                        (name) => fontOf(name).missingFile === true,
                    );

                    if (!areCertain && onlyCertainLetters) {
                        throw new PdfRefused('letters');
                    }
                    // Its first words were written with the font of this computer, so once more over them.
                    if (toLend.length > 0) {
                        await within(
                            lendLetters(toLend.map(fontOf)),
                            timeLimitMs,
                            stop,
                        );
                        await paint();
                    }

                    return { canvas, share, lettersUncertain: !areCertain };
                } catch (error) {
                    canvas.width = 0;
                    canvas.height = 0;

                    throw error;
                } finally {
                    page.cleanup();
                }
            },
        };
    } catch (error) {
        close();

        if (error instanceof PdfRefused) {
            throw error;
        }
        if (signal.aborted) {
            throw stopped();
        }

        throw new PdfRefused(isLocked(error) ? 'locked' : 'broken');
    }
}
